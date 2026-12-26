<?php

namespace Tests\Feature;

use App\Enums\PaymentTargetType;
use App\Enums\PricingMode;
use App\Models\Company;
use App\Models\Concours;
use App\Models\Formation;
use App\Models\Matiere;
use App\Models\Paiement;
use App\Models\Sujet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SujetAccessTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $candidat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
        $this->candidat = User::factory()->inscribedIn($this->company)->create();
    }

    private function sujetIn(Concours $concours, int $montant = 0): Sujet
    {
        $matiere = Matiere::factory()->create(['company_id' => $this->company->id, 'concours_id' => $concours->id]);

        return Sujet::factory()->create(['matiere_id' => $matiere->id, 'montant' => $montant, 'content' => 'Contenu secret']);
    }

    private function concours(PricingMode $mode, int $montant = 0): Concours
    {
        return Concours::factory()->pricedAt($mode, $montant)->create(['company_id' => $this->company->id]);
    }

    public function test_free_concours_content_is_readable(): void
    {
        $sujet = $this->sujetIn($this->concours(PricingMode::Gratuit));

        $this->actingAs($this->candidat)->getJson("/api/v1/sujets/{$sujet->id}/access")
            ->assertOk()
            ->assertJsonPath('hasAccess', true)
            ->assertJsonPath('reason', 'free')
            ->assertJsonPath('sujet.content', 'Contenu secret');
    }

    public function test_paid_concours_content_is_hidden_until_payment_is_validated(): void
    {
        $concours = $this->concours(PricingMode::ParConcours, 5000);
        $sujet = $this->sujetIn($concours);

        $this->actingAs($this->candidat)->getJson("/api/v1/sujets/{$sujet->id}/access")
            ->assertOk()
            ->assertJsonPath('hasAccess', false)
            ->assertJsonPath('montantRequired', 5000)
            ->assertJsonPath('sujet.content', null);

        $this->actingAs($this->candidat)->getJson("/api/v1/sujets/{$sujet->id}")
            ->assertOk()
            ->assertJsonPath('content', null);

        Paiement::factory()
            ->validatedFor(PaymentTargetType::Concours, $concours->id, $this->company->id)
            ->create(['user_id' => $this->candidat->id]);

        $this->actingAs($this->candidat)->getJson("/api/v1/sujets/{$sujet->id}/access")
            ->assertJsonPath('hasAccess', true)
            ->assertJsonPath('reason', 'paid_concours')
            ->assertJsonPath('sujet.content', 'Contenu secret');
    }

    public function test_sujet_lists_never_expose_content(): void
    {
        $sujet = $this->sujetIn($this->concours(PricingMode::Gratuit));

        $this->actingAs($this->candidat)->getJson("/api/v1/sujets?matiere_id={$sujet->matiere_id}")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.content', null);
    }

    public function test_free_sujet_bundled_in_a_formation_requires_the_formation(): void
    {
        $concours = $this->concours(PricingMode::ParSujet);
        $sujet = $this->sujetIn($concours, montant: 0);
        $formation = Formation::factory()->create(['company_id' => $this->company->id]);
        $formation->concours()->attach($concours);

        $this->actingAs($this->candidat)->getJson("/api/v1/sujets/{$sujet->id}/access")
            ->assertJsonPath('hasAccess', false)
            ->assertJsonPath('pricingMode', 'par_formation');

        Paiement::factory()
            ->validatedFor(PaymentTargetType::Formation, $formation->id, $this->company->id)
            ->create(['user_id' => $this->candidat->id]);

        $this->actingAs($this->candidat)->getJson("/api/v1/sujets/{$sujet->id}/access")
            ->assertJsonPath('hasAccess', true)
            ->assertJsonPath('reason', 'paid_formation');
    }

    public function test_paid_sujet_unlocks_only_that_sujet(): void
    {
        $concours = $this->concours(PricingMode::ParSujet);
        $paid = $this->sujetIn($concours, montant: 1000);
        $other = Sujet::factory()->create(['matiere_id' => $paid->matiere_id, 'montant' => 1000]);

        Paiement::factory()
            ->validatedFor(PaymentTargetType::Sujet, $paid->id, $this->company->id)
            ->create(['user_id' => $this->candidat->id]);

        $this->actingAs($this->candidat)->getJson("/api/v1/sujets/{$paid->id}/access")
            ->assertJsonPath('reason', 'paid_sujet');
        $this->actingAs($this->candidat)->getJson("/api/v1/sujets/{$other->id}/access")
            ->assertJsonPath('hasAccess', false);
    }

    public function test_staff_always_reads_content(): void
    {
        $sujet = $this->sujetIn($this->concours(PricingMode::ParConcours, 5000));
        $manager = User::factory()->managerOf($this->company)->create();

        $this->actingAs($manager)->getJson("/api/v1/sujets/{$sujet->id}")
            ->assertOk()
            ->assertJsonPath('content', 'Contenu secret');
    }

    public function test_candidate_not_inscribed_in_the_company_is_forbidden(): void
    {
        $sujet = $this->sujetIn($this->concours(PricingMode::Gratuit));
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->getJson("/api/v1/sujets/{$sujet->id}/access")->assertForbidden();
    }

    public function test_sujet_file_requires_a_valid_signature(): void
    {
        $sujet = $this->sujetIn($this->concours(PricingMode::Gratuit));
        $sujet->update(['file_path' => 'sujets/x.pdf']);

        $this->get("/api/v1/sujets/{$sujet->id}/file")->assertForbidden();
    }

    public function test_offline_payload_lists_the_catalogue_but_only_paid_content(): void
    {
        $concours = $this->concours(PricingMode::ParConcours, 5000);
        $sujet = $this->sujetIn($concours);
        $unpaid = $this->sujetIn($this->concours(PricingMode::ParConcours, 5000));

        Paiement::factory()
            ->validatedFor(PaymentTargetType::Concours, $concours->id, $this->company->id)
            ->create(['user_id' => $this->candidat->id]);

        $sujets = collect($this->actingAs($this->candidat)->getJson('/api/v1/me/acquisitions/offline')
            ->assertOk()
            ->assertJsonCount(2, 'concours')
            ->assertJsonCount(2, 'sujets')
            ->json('sujets'))->keyBy('id');

        $this->assertSame('Contenu secret', $sujets[$sujet->id]['content']);
        $this->assertTrue($sujets[$sujet->id]['access']['has_access']);
        $this->assertNull($sujets[$unpaid->id]['content']);
        $this->assertFalse($sujets[$unpaid->id]['access']['has_access']);
    }
}
