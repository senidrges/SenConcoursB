<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentProvider;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Paiement;
use App\Services\Payments\SebpayCheckout;
use App\Services\Payments\SebpayClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Notification signée de SebPay. Elle ne fait que déclencher une relecture : le
 * statut et le montant sont toujours lus auprès de SebPay.
 */
class SebpayWebhookController extends Controller
{
    public function __invoke(Request $request, Company $company, SebpayClient $client, SebpayCheckout $checkout): JsonResponse
    {
        $secret = $company->sebpayCredentials()->first()?->webhook_secret;
        $signature = (string) $request->header('X-SebPay-Webhook-Signature');

        if ($secret === null || ! $client->hasValidSignature($secret, $request->getContent(), $signature)) {
            return response()->json(['message' => 'Signature invalide.'], 401);
        }

        $reference = $request->json('external_reference');
        $paiement = is_string($reference) && Str::isUuid($reference)
            ? Paiement::query()
                ->whereKey($reference)
                ->where('company_id', $company->id)
                ->where('provider', PaymentProvider::Sebpay->value)
                ->first()
            : null;

        if ($paiement !== null) {
            try {
                $checkout->sync($paiement);
            } catch (BusinessRuleException) {
                // SebPay renverra la notification.
                return response()->json(['message' => 'Vérification impossible, à renvoyer.'], 503);
            }
        }

        return response()->json(['received' => true]);
    }
}
