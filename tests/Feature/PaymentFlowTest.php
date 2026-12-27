<?php

namespace Tests\Feature;

use App\Enums\PaymentTargetType;
use App\Enums\PricingMode;
use App\Enums\SessionStatus;
use App\Jobs\SendPushNotification;
use App\Models\Company;
use App\Models\CompanyMobileMoney;
use App\Models\Concours;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $candidat;

    private User $manager;

    private Concours $concours;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->company = Company::factory()->create();
        $this->candidat = User::factory()->inscribedIn($this->company)->create();
        $this->manager = User::factory()->managerOf($this->company)->create();
        $this->concours = Concours::factory()
            ->pricedAt(PricingMode::ParConcours, 5000)
            ->create(['company_id' => $this->company->id]);

        CompanyMobileMoney::create([
            'company_id' => $this->company->id,
            'network' => 'Wave',
            'phone_number' => '771112233',
        ]);
    }

    private function initiate(): Paiement
    {
        $id = $this->actingAs($this->candidat)->postJson('/api/v1/paiements/sessions', [
            'company_id' => $this->company->id,
            'target_type' => 'concours',
            'target_id' => $this->concours->id,
            'network' => 'Wave',
            'phone_number' => '770000000',
            'montant_requis' => 1,
        ])->assertCreated()->json('paiement.id');

        return Paiement::findOrFail($id);
    }

    private function submitProof(Paiement $paiement, string $transactionId = 'TX123', int $montant = 5000): TestResponse
    {
        return $this->actingAs($this->candidat)->postJson("/api/v1/paiements/{$paiement->id}/proof", [
            'numero_transaction' => $transactionId,
            'phone_number' => '770000000',
            'montant_paye' => $montant,
        ]);
    }

    public function test_manual_payment_is_refused_when_disabled_for_the_company(): void
    {
        $open = $this->initiate();

        foreach ([[], ['sebpay']] as $providers) {
            $this->company->update(['enabled_payment_providers' => $providers]);

            $this->actingAs($this->candidat)->postJson('/api/v1/paiements/sessions', [
                'company_id' => $this->company->id,
                'target_type' => 'concours',
                'target_id' => $this->concours->id,
                'network' => 'Wave',
                'phone_number' => '770000000',
            ])->assertUnprocessable()->assertJsonPath('message', 'Le paiement manuel n’est pas activé pour ce centre.');
        }

        $this->assertSame(1, Paiement::count());

        // Un candidat qui a déjà envoyé l'argent peut encore remettre sa preuve.
        $this->submitProof($open)->assertOk();
        $this->assertSame(SessionStatus::PendingVerification, $open->refresh()->session_status);
    }

    public function test_session_amount_is_computed_by_the_server(): void
    {
        $response = $this->actingAs($this->candidat)->postJson('/api/v1/paiements/sessions', [
            'company_id' => $this->company->id,
            'target_type' => 'concours',
            'target_id' => $this->concours->id,
            'network' => 'Wave',
            'phone_number' => '770000000',
        ]);

        $response->assertCreated()
            ->assertJsonPath('paiement.montant_requis', 5000)
            ->assertJsonPath('paiement.session_status', 'awaiting_proof')
            ->assertJsonPath('paiement.statut', 'en_attente')
            ->assertJsonPath('instructions.mobileMoneyNumbers.0.phoneNumber', '771112233');
    }

    public function test_full_cycle_from_proof_to_validation_unlocks_content(): void
    {
        $paiement = $this->initiate();

        $this->submitProof($paiement)
            ->assertOk()
            ->assertJsonPath('session_status', 'pending_verification')
            ->assertJsonPath('auto_check_result.check_passed', true);

        $this->assertDatabaseHas('notifications', ['user_id' => $this->manager->id, 'type' => 'payment_submitted']);
        Queue::assertPushed(SendPushNotification::class);

        $this->actingAs($this->manager)->postJson("/api/v1/paiements/{$paiement->id}/validate")
            ->assertOk()
            ->assertJsonPath('statut', 'valide');

        $this->assertDatabaseHas('notifications', ['user_id' => $this->candidat->id, 'type' => 'payment_validated']);

        $this->actingAs($this->candidat)
            ->getJson("/api/v1/me/acquisitions/concours?company_id={$this->company->id}&pricing_mode=par_concours")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $this->concours->id);
    }

    public function test_insufficient_amount_is_flagged_but_not_rejected(): void
    {
        $this->submitProof($this->initiate(), montant: 1000)
            ->assertJsonPath('session_status', 'pending_verification')
            ->assertJsonPath('auto_check_result.flags.0', 'insufficient_amount');
    }

    public function test_reused_transaction_id_is_automatically_rejected(): void
    {
        Paiement::factory()
            ->validatedFor(PaymentTargetType::Concours, $this->concours->id, $this->company->id)
            ->create(['numero_transaction' => 'TX-DUP']);

        $this->submitProof($this->initiate(), 'tx-dup')
            ->assertOk()
            ->assertJsonPath('session_status', 'rejected')
            ->assertJsonPath('auto_check_result.reason', 'duplicate_transaction');
    }

    public function test_expired_session_refuses_the_proof(): void
    {
        $paiement = $this->initiate();
        $this->travel(2)->hours();

        $this->submitProof($paiement)->assertUnprocessable();

        $this->assertSame(SessionStatus::Expired, $paiement->refresh()->session_status);
    }

    public function test_scheduled_command_expires_stale_sessions(): void
    {
        $paiement = $this->initiate();
        $this->travel(2)->hours();

        $this->artisan('paiements:expire')->assertSuccessful();

        $this->assertSame(SessionStatus::Expired, $paiement->refresh()->session_status);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->candidat->id, 'type' => 'payment_expired']);
    }

    public function test_manager_of_another_company_cannot_validate(): void
    {
        $paiement = $this->initiate();
        $this->submitProof($paiement);
        $intruder = User::factory()->managerOf(Company::factory()->create())->create();

        $this->actingAs($intruder)->postJson("/api/v1/paiements/{$paiement->id}/validate")->assertForbidden();
    }

    public function test_candidate_cannot_validate_their_own_payment(): void
    {
        $paiement = $this->initiate();
        $this->submitProof($paiement);

        $this->actingAs($this->candidat)->postJson("/api/v1/paiements/{$paiement->id}/validate")->assertForbidden();
    }

    public function test_validation_requires_a_submitted_proof(): void
    {
        $paiement = $this->initiate();

        $this->actingAs($this->manager)->postJson("/api/v1/paiements/{$paiement->id}/validate")->assertUnprocessable();
    }

    public function test_validated_payment_is_immutable(): void
    {
        $paiement = Paiement::factory()
            ->validatedFor(PaymentTargetType::Concours, $this->concours->id, $this->company->id)
            ->create(['user_id' => $this->candidat->id]);
        $superAdmin = User::factory()->superAdmin()->create();

        $this->actingAs($superAdmin)->deleteJson("/api/v1/paiements/{$paiement->id}")->assertUnprocessable();
        $this->actingAs($this->candidat)->deleteJson("/api/v1/paiements/{$paiement->id}/mine")->assertUnprocessable();
        $this->actingAs($this->manager)
            ->postJson("/api/v1/paiements/{$paiement->id}/reject", ['motif_rejet' => 'Erreur'])
            ->assertUnprocessable();

        $this->assertSame(SessionStatus::Validated, $paiement->refresh()->session_status);
    }

    public function test_candidate_can_hide_a_cancelled_payment(): void
    {
        $paiement = $this->initiate();

        $this->actingAs($this->candidat)->postJson("/api/v1/paiements/{$paiement->id}/cancel")
            ->assertJsonPath('session_status', 'cancelled');
        $this->actingAs($this->candidat)->deleteJson("/api/v1/paiements/{$paiement->id}/mine")->assertNoContent();

        $this->actingAs($this->candidat)->getJson('/api/v1/paiements/mine')->assertJsonCount(0);
    }

    public function test_already_paid_content_cannot_be_paid_twice(): void
    {
        Paiement::factory()
            ->validatedFor(PaymentTargetType::Concours, $this->concours->id, $this->company->id)
            ->create(['user_id' => $this->candidat->id]);

        $this->actingAs($this->candidat)->postJson('/api/v1/paiements/sessions', [
            'company_id' => $this->company->id,
            'target_type' => 'concours',
            'target_id' => $this->concours->id,
            'network' => 'Wave',
            'phone_number' => '770000000',
        ])->assertUnprocessable();
    }

    public function test_company_payment_list_includes_target_names(): void
    {
        $this->submitProof($this->initiate());

        $this->actingAs($this->manager)->getJson("/api/v1/paiements?company_id={$this->company->id}")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.target_name', $this->concours->name)
            ->assertJsonPath('0.user.id', $this->candidat->id);
    }
}
