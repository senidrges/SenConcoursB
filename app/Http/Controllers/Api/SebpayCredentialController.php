<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentProvider;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanyPaymentCredential;
use App\Services\Payments\SebpayClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Compte marchand SebPay d'un centre (super admin). Les secrets s'écrivent mais
 * ne se relisent pas.
 */
class SebpayCredentialController extends Controller
{
    public function show(Company $company): JsonResponse
    {
        Gate::authorize('update', $company);

        return $this->summary($company->sebpayCredentials()->first());
    }

    public function update(Request $request, Company $company, SebpayClient $client): JsonResponse
    {
        Gate::authorize('update', $company);

        $prefixes = config('services.sebpay.allow_sandbox') ? '(live|test)' : 'live';
        $data = $request->validate([
            'public_key' => ['required', 'string', 'max:255', "regex:/^pk_{$prefixes}_\S+$/"],
            'secret_key' => ['required', 'string', 'max:255', "regex:/^sk_{$prefixes}_\S+$/"],
            'webhook_secret' => ['required', 'string', 'max:255', 'regex:/^whsec_\S+$/'],
        ], [
            'public_key.*' => 'La clé publique doit commencer par pk_live_ (les clés de test sont refusées en production).',
            'secret_key.*' => 'La clé secrète doit commencer par sk_live_ (les clés de test sont refusées en production).',
            'webhook_secret.*' => 'Le secret des webhooks doit commencer par whsec_.',
        ]);

        $credentials = $company->sebpayCredentials()->firstOrNew();
        $credentials->fill([...$data, 'company_id' => $company->id, 'provider' => PaymentProvider::Sebpay]);

        $client->assertValidKeys($credentials);
        $credentials->save();

        return $this->summary($credentials);
    }

    /**
     * Supprime les clés et désactive SebPay pour le centre.
     */
    public function destroy(Company $company): JsonResponse
    {
        Gate::authorize('update', $company);

        DB::transaction(function () use ($company): void {
            $company->sebpayCredentials()->delete();

            if ($company->enabled_payment_providers !== null) {
                $company->update(['enabled_payment_providers' => array_values(
                    array_diff($company->enabled_payment_providers, [PaymentProvider::Sebpay->value]),
                )]);
            }
        });

        return $this->summary(null);
    }

    private function summary(?CompanyPaymentCredential $credentials): JsonResponse
    {
        return response()->json([
            'configured' => $credentials !== null,
            'sandbox' => $credentials?->isSandbox() ?? false,
            'public_key_hint' => $credentials ? mb_substr($credentials->public_key, 0, 8).'…'.mb_substr($credentials->public_key, -4) : null,
            'updated_at' => $credentials?->updated_at,
        ]);
    }
}
