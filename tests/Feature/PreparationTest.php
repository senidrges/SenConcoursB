<?php

namespace Tests\Feature;

use App\Enums\PaymentTargetType;
use App\Models\Company;
use App\Models\Concours;
use App\Models\Matiere;
use App\Models\Paiement;
use App\Models\Sujet;
use App\Models\User;
use App\Services\MediaStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PreparationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Concours $concours;

    private Matiere $matiere;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo('2026-12-27 10:00:00');

        $this->company = Company::factory()->create();
        $this->concours = Concours::factory()->create(['company_id' => $this->company->id, 'montant' => 20000]);
        $this->matiere = Matiere::factory()->create(['company_id' => $this->company->id]);
        $this->manager = User::factory()->managerOf($this->company)->create();
    }

    private function activate(?string $endsOn = '2027-09-30'): void
    {
        $this->artisan('preparation:setup', ['concours' => $this->concours->id, '--ends-on' => $endsOn])->assertSuccessful();
    }

    private function sujet(array $attributes = []): Sujet
    {
        return Sujet::factory()->create(['matiere_id' => $this->matiere->id, 'content' => 'Secret', ...$attributes]);
    }

    private function candidat(): User
    {
        return User::factory()->inscribedIn($this->company)->create();
    }

    private function assertAccess(User $user, Sujet $sujet, bool $expected, string $reason): void
    {
        $this->actingAs($user)->getJson("/api/v1/sujets/{$sujet->id}/access")
            ->assertOk()
            ->assertJsonPath('hasAccess', $expected)
            ->assertJsonPath('reason', $reason)
            ->assertJsonPath('sujet.content', $expected ? 'Secret' : null);
    }

    private function pay(User $user, string $type, string $targetId): Paiement
    {
        $id = $this->actingAs($user)->postJson('/api/v1/paiements/sessions', [
            'company_id' => $this->company->id, 'target_type' => $type, 'target_id' => $targetId,
            'network' => 'Wave', 'phone_number' => '70000000',
        ])->assertCreated()->json('paiement.id');
        $this->postJson("/api/v1/paiements/{$id}/proof", [
            'numero_transaction' => 'TX'.$id, 'phone_number' => '70000000', 'montant_paye' => 20000,
        ])->assertOk();
        $this->actingAs($this->manager)->postJson("/api/v1/paiements/{$id}/validate")->assertOk();

        return Paiement::findOrFail($id);
    }

    public function test_deploying_without_setup_changes_nothing(): void
    {
        $this->assertAccess($this->candidat(), $this->sujet(), true, 'free');
    }

    public function test_setup_dry_run_writes_nothing(): void
    {
        $this->artisan('preparation:setup', ['concours' => $this->concours->id, '--dry-run' => true])->assertSuccessful();

        $this->assertNull($this->company->refresh()->preparation_concours_id);
    }

    public function test_existing_candidates_keep_free_access_but_new_ones_pay(): void
    {
        $existing = User::factory()->create();
        $sujet = $this->sujet();
        $this->activate();

        $this->assertAccess($existing->refresh(), $sujet, true, 'free_account');

        $new = $this->candidat();
        $this->activate();
        $this->assertAccess($new->refresh(), $sujet, false, 'locked');
    }

    public function test_preparation_payment_opens_every_preparation_sujet_until_session_end(): void
    {
        $this->activate();
        $candidat = $this->candidat();
        $first = $this->sujet();
        $second = $this->sujet();
        $separate = $this->sujet(['is_preparation' => false, 'montant' => 1000]);

        $paiement = $this->pay($candidat, 'concours', $this->concours->id);

        $this->assertSame('2027-09-30', $paiement->access_until->format('Y-m-d'));
        $this->assertAccess($candidat, $first, true, 'paid_concours');
        $this->assertAccess($candidat, $second, true, 'paid_concours');
        $this->assertAccess($candidat, $separate, false, 'locked');

        $this->travelTo('2027-10-01 00:00:01');
        $this->assertAccess($candidat, $first, false, 'locked');
    }

    public function test_candidate_can_pay_again_for_the_next_session(): void
    {
        $this->activate();
        $candidat = $this->candidat();
        $sujet = $this->sujet();
        $this->pay($candidat, 'concours', $this->concours->id);

        $this->travelTo('2027-10-02');
        $this->actingAs($candidat)->postJson('/api/v1/paiements/sessions', [
            'company_id' => $this->company->id, 'target_type' => 'concours', 'target_id' => $this->concours->id,
            'network' => 'Wave', 'phone_number' => '70000000',
        ])->assertUnprocessable();

        $this->actingAs($this->manager)->patchJson('/api/v1/preparation', [
            'company_id' => $this->company->id, 'montant' => 25000, 'session_ends_on' => '2028-09-30',
        ])->assertOk()->assertJsonPath('montant', 25000);

        $this->assertSame(25000, $this->pay($candidat, 'concours', $this->concours->id)->montant_requis);
        $this->assertAccess($candidat, $sujet, true, 'paid_concours');
    }

    private function setEndDate(?string $date): void
    {
        $this->actingAs($this->manager)->patchJson('/api/v1/preparation', [
            'company_id' => $this->company->id, 'session_ends_on' => $date,
        ])->assertOk()->assertJsonPath('session_ends_on', $date);
    }

    public function test_access_stays_open_until_the_admin_sets_the_end_date(): void
    {
        $this->activate(null);
        $candidat = $this->candidat();
        $sujet = $this->sujet();
        $paiement = $this->pay($candidat, 'concours', $this->concours->id);

        $this->assertNull($paiement->access_until);
        $this->travelTo('2028-02-01');
        $this->assertAccess($candidat, $sujet, true, 'paid_concours');

        $this->setEndDate('2028-03-15');
        $this->assertSame('2028-03-15', $paiement->refresh()->access_until->format('Y-m-d'));
        $this->travelTo('2028-03-16 00:00:01');
        $this->assertAccess($candidat, $sujet, false, 'locked');
    }

    public function test_opening_a_new_session_does_not_reopen_past_accesses(): void
    {
        $this->activate();
        $candidat = $this->candidat();
        $separate = $this->sujet(['is_preparation' => false, 'montant' => 1000]);
        $this->pay($candidat, 'concours', $this->concours->id);
        $this->pay($candidat, 'sujet', $separate->id);

        $this->travelTo('2027-10-02');
        $this->setEndDate(null);

        $this->assertAccess($candidat, $this->sujet(), false, 'locked');
        $this->assertAccess($candidat, $separate, true, 'paid_sujet');
    }

    public function test_cleanup_removes_other_centres_but_nothing_of_the_kept_one(): void
    {
        Storage::fake(MediaStorage::PRIVATE_DISK);
        Storage::disk(MediaStorage::PRIVATE_DISK)->put('sujets/essai.pdf', 'x');
        Storage::disk(MediaStorage::PRIVATE_DISK)->put('sujets/garde.pdf', 'x');

        $other = Company::factory()->create();
        $otherManager = User::factory()->managerOf($other)->create();
        $otherConcours = Concours::factory()->create(['company_id' => $other->id]);
        $otherMatiere = Matiere::factory()->create(['company_id' => $other->id, 'concours_id' => $otherConcours->id]);
        $otherSujet = Sujet::factory()->create(['matiere_id' => $otherMatiere->id, 'file_path' => 'sujets/essai.pdf']);
        $otherPaiement = Paiement::factory()->validatedFor(PaymentTargetType::Concours, $otherConcours->id, $other->id)->create();
        $sujet = $this->sujet(['file_path' => 'sujets/garde.pdf']);
        $this->activate();
        $paiement = $this->pay($this->candidat(), 'concours', $this->concours->id);
        $users = User::count();
        $command = ['company' => $this->company->id, '--avec-sujets' => true];

        $this->artisan('centre:garder', $command)->assertSuccessful();
        $this->assertModelExists($otherSujet);

        $this->artisan('centre:garder', [...$command, '--confirm' => true])->assertSuccessful();
        $this->assertDatabaseCount('companies', 1);
        $this->assertModelMissing($otherSujet);
        $this->assertModelMissing($otherPaiement);
        Storage::disk(MediaStorage::PRIVATE_DISK)->assertMissing('sujets/essai.pdf');

        $this->assertModelExists($sujet);
        $this->assertModelExists($paiement);
        $this->assertModelExists($otherManager);
        $this->assertSame($users, User::count());
        $this->assertSame($this->concours->id, $this->company->refresh()->preparation_concours_id);
        Storage::disk(MediaStorage::PRIVATE_DISK)->assertExists('sujets/garde.pdf');
    }

    public function test_cleanup_is_refused_when_it_could_lose_real_data(): void
    {
        $other = Company::factory()->create();
        Concours::factory()->create(['company_id' => $other->id]);
        $sujet = $this->sujet();

        $this->artisan('centre:garder', ['company' => $other->id, '--confirm' => true])->assertFailed();
        $this->assertModelExists($sujet);

        $this->activate();
        $this->artisan('centre:garder', ['company' => $other->id, '--confirm' => true, '--avec-sujets' => true])->assertFailed();
        $this->assertModelExists($sujet);
        $this->assertModelExists($this->company);
    }

    public function test_separate_sujet_is_bought_alone_without_expiry(): void
    {
        $this->activate();
        $candidat = $this->candidat();
        $separate = $this->sujet(['is_preparation' => false, 'montant' => 1000]);

        $this->assertNull($this->pay($candidat, 'sujet', $separate->id)->access_until);
        $this->assertAccess($candidat, $separate, true, 'paid_sujet');
        $this->assertAccess($candidat, $this->sujet(), false, 'locked');
    }

    public function test_separate_sujet_requires_a_price(): void
    {
        $sujet = $this->sujet();

        $this->actingAs($this->manager)->patchJson("/api/v1/sujets/{$sujet->id}", ['is_preparation' => false])
            ->assertJsonValidationErrors('montant');
        $this->patchJson("/api/v1/sujets/{$sujet->id}", ['is_preparation' => false, 'montant' => 500])
            ->assertOk()->assertJsonPath('is_preparation', false);
    }

    public function test_new_candidate_joins_the_only_centre(): void
    {
        $this->activate();

        $this->postJson('/api/v1/auth/register', [
            'full_name' => 'Awa', 'email' => 'awa@example.com', 'phone' => '70000000', 'password' => 'secret123',
        ])->assertCreated()->assertJsonPath('user.free_access', false);

        $this->assertDatabaseHas('candidate_inscriptions', ['company_id' => $this->company->id, 'is_active' => true]);
    }

    public function test_candidate_cannot_change_the_preparation(): void
    {
        $this->activate();

        $this->actingAs($this->candidat())
            ->patchJson('/api/v1/preparation', ['company_id' => $this->company->id, 'montant' => 1])
            ->assertForbidden();
    }

    public function test_manager_lists_candidates_with_their_access(): void
    {
        $this->activate();
        $paid = $this->candidat();
        $unpaid = $this->candidat();
        $this->pay($paid, 'concours', $this->concours->id);
        $url = "/api/v1/preparation/candidats?company_id={$this->company->id}";

        $rows = collect($this->actingAs($this->manager)->getJson($url)->assertOk()->assertJsonCount(2)->json())->keyBy('id');

        $this->assertTrue($rows[$paid->id]['has_access']);
        $this->assertNotNull($rows[$paid->id]['access_until']);
        $this->assertFalse($rows[$unpaid->id]['has_access']);
        $this->actingAs($unpaid)->getJson($url)->assertForbidden();
    }

    public function test_offline_payload_hides_content_after_expiry(): void
    {
        $this->activate();
        $candidat = $this->candidat();
        $this->sujet();
        Paiement::factory()->validatedFor(PaymentTargetType::Concours, $this->concours->id, $this->company->id)
            ->create(['user_id' => $candidat->id, 'access_until' => now()->subDay()]);

        $this->actingAs($candidat)->getJson('/api/v1/me/acquisitions/offline')
            ->assertOk()->assertJsonPath('sujets.0.content', null)->assertJsonCount(0, 'paiements');
    }
}
