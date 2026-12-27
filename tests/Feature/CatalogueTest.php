<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Concours;
use App\Models\Matiere;
use App\Models\Ministere;
use App\Models\Niveau;
use App\Models\TypeConcours;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogueTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
        $this->manager = User::factory()->managerOf($this->company)->create();
    }

    public function test_manager_creates_a_concours_with_its_relations(): void
    {
        $type = TypeConcours::factory()->create(['company_id' => $this->company->id]);
        $ministere = Ministere::factory()->create(['company_id' => $this->company->id]);
        $niveau = Niveau::factory()->create(['company_id' => $this->company->id]);

        $this->actingAs($this->manager)->postJson('/api/v1/concours', [
            'company_id' => $this->company->id,
            'type_concours_id' => $type->id,
            'ministere_id' => $ministere->id,
            'niveau_id' => $niveau->id,
            'name' => 'ENA 2026',
            'pricing_mode' => 'par_concours',
            'montant' => 10000,
        ])
            ->assertCreated()
            ->assertJsonPath('type_concours.id', $type->id)
            ->assertJsonPath('niveau.id', $niveau->id)
            ->assertJsonPath('created_by', $this->manager->id);
    }

    public function test_concours_cannot_reference_another_company_reference_data(): void
    {
        $foreignType = TypeConcours::factory()->create();
        $ministere = Ministere::factory()->create(['company_id' => $this->company->id]);

        $this->actingAs($this->manager)->postJson('/api/v1/concours', [
            'company_id' => $this->company->id,
            'type_concours_id' => $foreignType->id,
            'ministere_id' => $ministere->id,
            'name' => 'Intrus',
        ])->assertUnprocessable()->assertJsonValidationErrors('type_concours_id');
    }

    public function test_candidates_only_see_active_items_of_their_companies(): void
    {
        Niveau::factory()->create(['company_id' => $this->company->id, 'name' => 'Visible']);
        Niveau::factory()->create(['company_id' => $this->company->id, 'name' => 'Masqué', 'is_active' => false]);
        $candidat = User::factory()->inscribedIn($this->company)->create();

        $this->actingAs($candidat)->getJson("/api/v1/niveaux?company_id={$this->company->id}")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Visible');

        $this->actingAs($this->manager)->getJson("/api/v1/niveaux?company_id={$this->company->id}")
            ->assertJsonCount(2);

        $this->actingAs(User::factory()->create())->getJson("/api/v1/niveaux?company_id={$this->company->id}")
            ->assertForbidden();
    }

    public function test_candidate_cannot_modify_the_catalogue(): void
    {
        $candidat = User::factory()->inscribedIn($this->company)->create();
        $niveau = Niveau::factory()->create(['company_id' => $this->company->id]);

        $this->actingAs($candidat)->postJson('/api/v1/niveaux', ['company_id' => $this->company->id, 'name' => 'X'])
            ->assertForbidden();
        $this->actingAs($candidat)->patchJson("/api/v1/niveaux/{$niveau->id}", ['name' => 'X'])->assertForbidden();
        $this->actingAs($candidat)->deleteJson("/api/v1/niveaux/{$niveau->id}")->assertForbidden();
    }

    public function test_deleting_a_used_type_concours_is_refused(): void
    {
        $concours = Concours::factory()->create(['company_id' => $this->company->id]);

        $this->actingAs($this->manager)->deleteJson("/api/v1/types-concours/{$concours->type_concours_id}")
            ->assertConflict();
    }

    public function test_toggle_active_in_bulk(): void
    {
        $niveaux = Niveau::factory()->count(2)->create(['company_id' => $this->company->id]);

        $this->actingAs($this->manager)->postJson('/api/v1/niveaux/toggle-active', [
            'ids' => $niveaux->modelKeys(),
            'is_active' => false,
        ])->assertNoContent();

        $this->assertSame(0, Niveau::where('is_active', true)->count());
    }

    public function test_matiere_icon_upload_returns_a_public_url(): void
    {
        Storage::fake('public');

        $response = $this->actingAs($this->manager)->post('/api/v1/matieres', [
            'company_id' => $this->company->id,
            'name' => 'Mathématiques',
            'icon' => UploadedFile::fake()->image('icon.png'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated();
        $this->assertStringContainsString('/storage/matiere-icons/', $response->json('icon_url'));
        Storage::disk('public')->assertExists(Matiere::first()->icon_path);
    }

    public function test_sujet_file_upload_is_private_and_served_through_a_signed_url(): void
    {
        Storage::fake('local');
        $matiere = Matiere::factory()->create(['company_id' => $this->company->id]);

        $url = $this->actingAs($this->manager)->post('/api/v1/sujets', [
            'company_id' => $this->company->id,
            'matiere_id' => $matiere->id,
            'title' => 'Épreuve 2025',
            'type' => 'upload',
            'file' => UploadedFile::fake()->create('epreuve.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('file_name', 'epreuve.pdf')
            ->json('file_url');

        $this->get($url)->assertOk();
    }

    public function test_formation_is_linked_to_its_concours(): void
    {
        $concours = Concours::factory()->count(2)->create(['company_id' => $this->company->id]);

        $id = $this->actingAs($this->manager)->postJson('/api/v1/formations', [
            'company_id' => $this->company->id,
            'name' => 'Pack Fonction publique',
            'montant' => 20000,
            'concours_ids' => $concours->modelKeys(),
        ])->assertCreated()->assertJsonPath('concours_count', 2)->json('id');

        $this->actingAs($this->manager)->postJson('/api/v1/formations', [
            'company_id' => $this->company->id,
            'name' => 'Pack Fonction publique',
            'montant' => 1,
            'concours_ids' => $concours->modelKeys(),
        ])->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->actingAs($this->manager)->patchJson("/api/v1/formations/{$id}", ['concours_ids' => [$concours[0]->id]])
            ->assertOk()
            ->assertJsonPath('concours_count', 1);
    }

    public function test_manager_cannot_create_a_super_admin(): void
    {
        $this->actingAs($this->manager)->postJson('/api/v1/users', [
            'company_id' => $this->company->id,
            'full_name' => 'Nouveau',
            'email' => 'nouveau@example.com',
            'phone' => '770000000',
            'password' => 'motdepasse123',
            'role' => 'super_admin',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
    }

    public function test_manager_cannot_grant_or_remove_the_company_owner_role(): void
    {
        $this->actingAs($this->manager)->postJson('/api/v1/users', [
            'company_id' => $this->company->id,
            'full_name' => 'Nouveau',
            'email' => 'nouveau@example.com',
            'phone' => '770000000',
            'password' => 'motdepasse123',
            'role' => 'super_admin_entreprise',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');

        $owner = User::factory()->create(['company_id' => $this->company->id, 'role' => 'super_admin_entreprise']);
        $staff = User::factory()->create(['company_id' => $this->company->id, 'role' => 'formateur']);

        foreach (['super_admin', 'super_admin_entreprise'] as $role) {
            $this->patchJson("/api/v1/users/{$staff->id}", ['role' => $role])
                ->assertUnprocessable()->assertJsonValidationErrors('role');
        }

        $this->patchJson("/api/v1/users/{$staff->id}", ['role' => 'admin'])->assertOk();
        $this->patchJson("/api/v1/users/{$owner->id}", ['role' => 'admin'])->assertUnprocessable();
        $this->patchJson("/api/v1/users/{$owner->id}", ['role' => 'super_admin_entreprise', 'full_name' => 'Renommé'])
            ->assertOk()
            ->assertJsonPath('full_name', 'Renommé');
    }

    public function test_super_admin_creates_a_company_and_its_administrator(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();

        $this->actingAs($superAdmin)->postJson('/api/v1/companies', [
            'name' => 'Prépa Excellence',
            'email' => 'contact@prepa.sn',
            'responsible_name' => 'Fatou Sall',
            'responsible_phone' => '771234567',
            'policy_accepted' => true,
        ])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'contact@prepa.sn', 'role' => 'super_admin_entreprise']);
    }
}
