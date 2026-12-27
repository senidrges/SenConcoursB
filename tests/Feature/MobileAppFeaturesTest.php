<?php

namespace Tests\Feature;

use App\Enums\CompanyValidationStatus;
use App\Enums\PricingMode;
use App\Models\AppNotification;
use App\Models\Company;
use App\Models\Concours;
use App\Models\Matiere;
use App\Models\SecuritySetting;
use App\Models\Sujet;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MobileAppFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private const QCM = [[
        'id' => 'q1',
        'question' => 'Capitale du Burkina Faso ?',
        'choices' => [['id' => 'A', 'text' => 'Ouagadougou'], ['id' => 'B', 'text' => 'Bobo-Dioulasso']],
        'correct_choice_id' => 'A',
        'explanation' => 'Ouagadougou est la capitale.',
    ]];

    public function test_super_admin_creates_a_company_with_a_separate_administrator(): void
    {
        Notification::fake();

        $this->actingAs(User::factory()->superAdmin()->create())->postJson('/api/v1/companies', [
            'latitude' => 12.37,
            'longitude' => -1.52,
            'admin' => ['email' => 'Admin@Centre.bf', 'phone' => '70000000'],
        ])
            ->assertCreated()
            ->assertJsonPath('validation_status', 'validated')
            ->assertJsonPath('latitude', 12.37)
            ->assertJsonPath('enabled_payment_providers', ['manual_momo'])
            ->assertJson(fn ($json) => $json->whereType('join_code', 'string')->etc());

        Notification::assertSentTo(User::firstWhere('email', 'admin@centre.bf'), ResetPassword::class);
    }

    public function test_self_service_company_is_hidden_until_validated(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $candidat = User::factory()->create();

        $id = $this->postJson('/api/v1/companies/self-service', [
            'name' => 'Centre Libre',
            'admin' => ['email' => 'chef@libre.bf', 'phone' => '70000001', 'password' => 'secret1'],
        ])->assertCreated()->assertJsonPath('validation_status', 'pending')->json('id');

        $this->assertSame(1, AppNotification::where('user_id', $superAdmin->id)->where('type', 'company_pending_validation')->count());

        $this->actingAs($candidat)->getJson('/api/v1/companies')->assertOk()->assertJsonCount(0);
        $this->actingAs($candidat)->getJson("/api/v1/companies/{$id}")->assertForbidden();
        $this->actingAs($candidat)->postJson('/api/v1/inscriptions', ['company_id' => $id])->assertNotFound();
        $this->actingAs($candidat)->postJson("/api/v1/companies/{$id}/validate")->assertForbidden();

        $manager = User::firstWhere('email', 'chef@libre.bf');
        $this->actingAs($manager)->postJson("/api/v1/companies/{$id}/validate")->assertForbidden();

        $this->actingAs($superAdmin)->postJson("/api/v1/companies/{$id}/validate")
            ->assertOk()->assertJsonPath('validation_status', 'validated');

        $this->assertSame(1, AppNotification::where('user_id', $manager->id)->where('type', 'company_validated')->count());
        $this->actingAs($candidat)->postJson('/api/v1/inscriptions', ['company_id' => $id])->assertCreated();
        $this->actingAs($candidat)->getJson("/api/v1/companies/{$id}")->assertOk()->assertJsonMissingPath('join_code');
    }

    public function test_super_admin_filters_pending_companies_and_sets_payment_providers(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        Company::factory()->create();
        $pending = Company::factory()->create(['validation_status' => CompanyValidationStatus::Pending]);

        $this->actingAs($superAdmin)->getJson('/api/v1/companies?validation_status=pending')
            ->assertJsonCount(1)->assertJsonPath('0.id', $pending->id);

        $this->actingAs($superAdmin)->patchJson("/api/v1/companies/{$pending->id}", ['enabled_payment_providers' => []])
            ->assertOk()->assertJsonPath('enabled_payment_providers', []);
        $this->actingAs($superAdmin)->patchJson("/api/v1/companies/{$pending->id}", ['enabled_payment_providers' => ['manual_momo']])
            ->assertOk()->assertJsonPath('enabled_payment_providers', ['manual_momo']);

        $this->actingAs($superAdmin)->patchJson("/api/v1/companies/{$pending->id}", ['enabled_payment_providers' => ['manual_momo', 'sebpay']])
            ->assertUnprocessable()->assertJsonPath('message', 'Ce mode de paiement n’est pas encore disponible.');

        $this->actingAs($superAdmin)->patchJson("/api/v1/companies/{$pending->id}", ['enabled_payment_providers' => ['inconnu']])
            ->assertUnprocessable();
    }

    public function test_qcm_is_only_sent_to_candidates_with_access(): void
    {
        $company = Company::factory()->create();
        $manager = User::factory()->managerOf($company)->create();
        $candidat = User::factory()->inscribedIn($company)->create();
        $concours = Concours::factory()->create([
            'company_id' => $company->id, 'pricing_mode' => PricingMode::ParConcours, 'montant' => 5000,
        ]);
        $locked = Matiere::factory()->create(['company_id' => $company->id, 'concours_id' => $concours->id]);
        $free = Matiere::factory()->create(['company_id' => $company->id, 'concours_id' => null]);

        $create = fn (Matiere $matiere) => $this->actingAs($manager)->postJson('/api/v1/sujets', [
            'company_id' => $company->id,
            'matiere_id' => $matiere->id,
            'title' => 'QCM',
            'type' => 'qcm',
            'qcm_questions' => self::QCM,
        ])->assertCreated()->assertJsonPath('qcm_questions', self::QCM)->json('id');

        $lockedId = $create($locked);
        $freeId = $create($free);

        $this->actingAs($candidat)->getJson("/api/v1/sujets/{$lockedId}/access")
            ->assertOk()->assertJsonPath('hasAccess', false)->assertJsonPath('sujet.qcm_questions', null);
        $this->actingAs($candidat)->getJson("/api/v1/sujets/{$freeId}/access")
            ->assertOk()->assertJsonPath('sujet.qcm_questions', self::QCM);

        $offline = collect($this->actingAs($candidat)->getJson('/api/v1/me/acquisitions/offline')->assertOk()->json('sujets'))->keyBy('id');
        $this->assertNull($offline[$lockedId]['qcm_questions']);
        $this->assertSame(self::QCM, $offline[$freeId]['qcm_questions']);
        $this->assertSame(1, Sujet::where('id', $freeId)->count());
    }

    public function test_gesture_settings_are_public_but_secrets_are_not(): void
    {
        $this->getJson('/api/v1/security/gestures')->assertExactJson([
            'company_gesture_mode' => 'taps', 'company_gesture_taps' => 7,
            'super_admin_gesture_mode' => 'taps', 'super_admin_gesture_taps' => 11,
        ]);

        $this->patchJson('/api/v1/security/settings', ['company_gesture_taps' => 3])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->patchJson('/api/v1/security/settings', ['company_gesture_taps' => 3])->assertForbidden();

        $this->actingAs(User::factory()->superAdmin()->create())->patchJson('/api/v1/security/settings', [
            'company_gesture_mode' => 'phrase',
            'company_gesture_phrase' => 'ouvre-toi',
        ])->assertOk()->assertJsonMissingPath('company_gesture_phrase_hash');

        $this->postJson('/api/v1/security/gestures/verify', ['gesture' => 'company', 'phrase' => 'ouvre-toi'])->assertJsonPath('valid', true);
        $this->postJson('/api/v1/security/gestures/verify', ['gesture' => 'company', 'phrase' => 'non'])->assertJsonPath('valid', false);
        $this->postJson('/api/v1/security/gestures/verify', ['gesture' => 'super_admin', 'phrase' => 'ouvre-toi'])->assertJsonPath('valid', false);
    }

    public function test_super_admin_registration_requires_the_configured_secret(): void
    {
        $payload = ['email' => 'boss@example.com', 'phone' => '70000002', 'password' => 'secret1', 'secret' => 'sesame'];

        $this->postJson('/api/v1/auth/register-super-admin', $payload)->assertForbidden();

        SecuritySetting::current()->update(['super_admin_registration_secret_hash' => bcrypt('sesame')]);

        $this->postJson('/api/v1/auth/register-super-admin', [...$payload, 'secret' => 'faux'])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'boss@example.com']);

        $this->postJson('/api/v1/auth/register-super-admin', $payload)->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'boss@example.com', 'role' => 'super_admin']);
    }

    public function test_sensitive_public_routes_are_rate_limited(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/security/gestures/verify', ['gesture' => 'company', 'phrase' => "essai {$attempt}"])->assertOk();
        }

        $this->postJson('/api/v1/security/gestures/verify', ['gesture' => 'company', 'phrase' => 'x'])->assertTooManyRequests();
    }
}
