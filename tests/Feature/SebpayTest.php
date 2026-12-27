<?php

namespace Tests\Feature;

use App\Enums\PaymentProvider;
use App\Enums\PricingMode;
use App\Enums\SessionStatus;
use App\Models\AppNotification;
use App\Models\Company;
use App\Models\Concours;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SebpayTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = ['public_key' => 'pk_test_abcd1234', 'secret_key' => 'sk_test_secret', 'webhook_secret' => 'whsec_signature'];

    private Company $company;

    private User $candidat;

    private Concours $concours;

    /** @var array<string, mixed> Réponse de SebPay à la lecture d'une session. */
    private array $remote = [];

    private bool $sebpayDown = false;

    private int $created = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['services.sebpay.enabled' => true, 'services.sebpay.allow_sandbox' => true]);

        $this->company = Company::factory()->create(['enabled_payment_providers' => ['sebpay']]);
        $this->company->sebpayCredentials()->create([...self::KEYS, 'provider' => PaymentProvider::Sebpay]);
        $this->candidat = User::factory()->inscribedIn($this->company)->create();
        $this->concours = Concours::factory()
            ->pricedAt(PricingMode::ParConcours, 5000)
            ->create(['company_id' => $this->company->id]);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if ($this->sebpayDown) {
                throw new ConnectionException('timeout');
            }

            if (str_contains($request->url(), '/operators')) {
                return $request->header('X-Secret-Key')[0] === 'sk_test_wrong'
                    ? Http::response(['success' => false, 'message' => 'Invalid'], 401)
                    : Http::response(['success' => true, 'data' => [['slug' => 'orange-bf']]]);
            }

            if ($request->method() === 'POST') {
                $this->created++;
                $this->remote = [
                    'id' => "cs_{$this->created}", 'status' => 'open', 'transaction_id' => null, 'transaction_status' => null,
                    'amount' => $request['amount'], 'currency' => 'XOF', 'external_reference' => $request['external_reference'],
                    'checkout_url' => "https://pay.test/cs_{$this->created}", 'expires_at' => now()->addMinutes(30)->toIso8601String(),
                ];

                return Http::response(['success' => true, 'data' => $this->remote], 201);
            }

            return Http::response(['success' => true, 'data' => $this->remote]);
        });
    }

    private function initiate(): TestResponse
    {
        return $this->actingAs($this->candidat)->postJson('/api/v1/paiements/sessions', [
            'company_id' => $this->company->id,
            'target_type' => 'concours',
            'target_id' => $this->concours->id,
            'provider' => 'sebpay',
        ]);
    }

    private function started(): Paiement
    {
        return Paiement::findOrFail($this->initiate()->assertCreated()->json('paiement.id'));
    }

    private function approve(): void
    {
        $this->remote = [...$this->remote, 'status' => 'completed', 'transaction_status' => 'approved', 'transaction_id' => 'TX-SEB-1'];
    }

    private function sync(Paiement $paiement): TestResponse
    {
        return $this->actingAs($this->candidat)->postJson("/api/v1/paiements/{$paiement->id}/sync");
    }

    private function webhook(Paiement $paiement, ?string $secret = null, ?int $time = null, ?Company $company = null): TestResponse
    {
        $body = json_encode(['event_id' => 'evt_1', 'status' => 'approved', 'external_reference' => $paiement->id]);
        $time ??= now()->getTimestamp();
        $signature = hash_hmac('sha256', "{$time}.{$body}", $secret ?? self::KEYS['webhook_secret']);

        return $this->call('POST', '/api/v1/webhooks/sebpay/'.($company ?? $this->company)->id, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SEBPAY_WEBHOOK_SIGNATURE' => "t={$time},v1=ancienne,v1={$signature}",
        ], content: $body);
    }

    public function test_checkout_is_created_with_the_server_amount_and_company_keys(): void
    {
        $this->initiate()->assertCreated()
            ->assertJsonPath('instructions.mode', 'redirect')
            ->assertJsonPath('instructions.paymentUrl', 'https://pay.test/cs_1')
            ->assertJsonPath('paiement.provider', 'sebpay')
            ->assertJsonPath('paiement.montant_requis', 5000);

        $paiement = Paiement::sole();
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.sandbox.sebpay.africa/api/v1/checkout/sessions'
            && $request->hasHeader('X-Public-Key', 'pk_test_abcd1234')
            && $request->hasHeader('X-Secret-Key', 'sk_test_secret')
            && $request['amount'] === 5000
            && $request['external_reference'] === $paiement->id
            && str_ends_with($request['redirect_url'], '/paiement/retour'));
    }

    public function test_approved_payment_opens_access_once(): void
    {
        $paiement = $this->started();
        $this->sync($paiement)->assertOk()->assertJsonPath('session_status', 'awaiting_proof');

        $this->approve();
        $this->sync($paiement)->assertOk()->assertJsonPath('session_status', 'validated')
            ->assertJsonPath('montant_paye', 5000)->assertJsonPath('numero_transaction', 'TX-SEB-1');
        $this->webhook($paiement)->assertOk();

        $this->assertSame(1, AppNotification::count());
        $this->initiate()->assertUnprocessable()->assertJsonPath('message', 'Vous avez déjà accès à ce contenu.');
    }

    public function test_webhook_requires_a_valid_and_recent_signature(): void
    {
        $paiement = $this->started();
        $this->approve();

        $this->webhook($paiement, secret: 'sk_test_secret')->assertUnauthorized();
        $this->webhook($paiement, time: now()->subMinutes(6)->getTimestamp())->assertUnauthorized();
        $this->webhook($paiement, company: Company::factory()->create())->assertUnauthorized();
        $this->assertSame(SessionStatus::AwaitingProof, $paiement->refresh()->session_status);

        $this->webhook($paiement)->assertOk();
        $this->assertSame(SessionStatus::Validated, $paiement->refresh()->session_status);
    }

    public function test_webhook_alone_never_validates(): void
    {
        $paiement = $this->started();

        $this->webhook($paiement)->assertOk();
        $this->assertSame(SessionStatus::AwaitingProof, $paiement->refresh()->session_status);

        $this->sebpayDown = true;
        $this->webhook($paiement)->assertStatus(503);
    }

    public function test_unexpected_amount_is_left_to_the_centre(): void
    {
        $paiement = $this->started();
        $this->approve();
        $this->remote['amount'] = 100;

        $this->sync($paiement)->assertOk()->assertJsonPath('session_status', 'pending_verification')
            ->assertJsonPath('auto_check_result.flags', ['amount_mismatch']);

        $manager = User::factory()->managerOf($this->company)->create();
        $this->actingAs($manager)->postJson("/api/v1/paiements/{$paiement->id}/reject", ['motif_rejet' => 'Montant faux'])->assertOk();

        // La relecture ne revient pas sur la décision du centre.
        $this->artisan('paiements:sync-sebpay')->assertSuccessful();
        $this->assertSame(SessionStatus::Rejected, $paiement->refresh()->session_status);
    }

    public function test_open_checkout_is_reused_and_pending_payment_blocks_a_second_one(): void
    {
        $first = $this->started();
        $this->assertSame($first->id, $this->started()->id);
        $this->assertSame(1, $this->created);

        $this->remote['transaction_status'] = 'pending';
        $this->initiate()->assertUnprocessable();
        $this->actingAs($this->candidat)->postJson("/api/v1/paiements/{$first->id}/cancel")->assertUnprocessable();
        $this->assertSame(1, Paiement::count());
    }

    public function test_payment_received_after_cancellation_still_opens_access(): void
    {
        $paiement = $this->started();
        $this->actingAs($this->candidat)->postJson("/api/v1/paiements/{$paiement->id}/cancel")
            ->assertOk()->assertJsonPath('session_status', 'cancelled');
        $this->approve();

        $this->artisan('paiements:sync-sebpay')->assertSuccessful();
        $this->assertSame(SessionStatus::Validated, $paiement->refresh()->session_status);
    }

    public function test_only_sebpay_expires_its_sessions(): void
    {
        $paiement = $this->started();
        $this->travel(40)->minutes();

        $this->artisan('paiements:expire')->assertSuccessful();
        $this->assertSame(SessionStatus::AwaitingProof, $paiement->refresh()->session_status);

        $this->remote['status'] = 'expired';
        $this->artisan('paiements:sync-sebpay')->assertSuccessful();
        $this->assertSame(SessionStatus::Expired, $paiement->refresh()->session_status);
    }

    public function test_candidate_cannot_submit_a_manual_proof_for_sebpay(): void
    {
        $paiement = $this->started();

        $this->actingAs($this->candidat)->postJson("/api/v1/paiements/{$paiement->id}/proof", [
            'numero_transaction' => 'FAUX', 'phone_number' => '70000000', 'montant_paye' => 5000,
        ])->assertUnprocessable();
        $this->assertSame(SessionStatus::AwaitingProof, $paiement->refresh()->session_status);

        $other = User::factory()->inscribedIn($this->company)->create();
        $this->actingAs($other)->postJson("/api/v1/paiements/{$paiement->id}/sync")->assertForbidden();
    }

    public function test_sebpay_is_refused_when_off_or_unreachable(): void
    {
        $this->sebpayDown = true;
        $this->initiate()->assertUnprocessable();

        $this->sebpayDown = false;
        $this->company->update(['enabled_payment_providers' => ['manual_momo']]);
        $this->initiate()->assertUnprocessable();

        $this->company->update(['enabled_payment_providers' => ['sebpay']]);
        config(['services.sebpay.enabled' => false]);
        $this->initiate()->assertUnprocessable();

        $this->assertSame(0, Paiement::count());
    }

    public function test_super_admin_manages_keys_without_ever_reading_secrets(): void
    {
        $company = Company::factory()->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $manager = User::factory()->managerOf($company)->create();
        $url = "/api/v1/companies/{$company->id}/sebpay";

        $this->actingAs($manager)->putJson($url, self::KEYS)->assertForbidden();
        $this->actingAs($manager)->getJson($url)->assertForbidden();

        $this->actingAs($superAdmin);
        $this->patchJson("/api/v1/companies/{$company->id}", ['enabled_payment_providers' => ['sebpay']])
            ->assertUnprocessable()->assertJsonPath('message', 'Enregistrez d’abord les clés SebPay de ce centre.');
        $this->putJson($url, [...self::KEYS, 'secret_key' => 'sk_test_wrong'])->assertUnprocessable();
        $this->getJson($url)->assertOk()->assertJsonPath('configured', false);

        $response = $this->putJson($url, self::KEYS)->assertOk()->assertJsonPath('configured', true)->assertJsonPath('sandbox', true);
        $this->assertStringNotContainsString('sk_test_secret', $response->getContent());
        $this->assertStringNotContainsString('sk_test_secret', json_encode(DB::table('company_payment_credentials')->get()));

        $this->patchJson("/api/v1/companies/{$company->id}", ['enabled_payment_providers' => ['manual_momo', 'sebpay']])
            ->assertOk()->assertJsonPath('enabled_payment_providers', ['manual_momo', 'sebpay']);
        $this->deleteJson($url)->assertOk();
        $this->getJson("/api/v1/companies/{$company->id}")->assertJsonPath('enabled_payment_providers', ['manual_momo']);
    }

    public function test_test_keys_are_refused_in_production(): void
    {
        config(['services.sebpay.allow_sandbox' => false]);

        $this->actingAs(User::factory()->superAdmin()->create())
            ->putJson("/api/v1/companies/{$this->company->id}/sebpay", self::KEYS)->assertUnprocessable();
    }

    public function test_return_page_reopens_the_application(): void
    {
        $this->get('/paiement/retour?checkout_session_id=cs_1')->assertOk()->assertSee('concours://paiement-termine');
    }
}
