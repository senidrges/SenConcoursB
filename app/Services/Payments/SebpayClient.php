<?php

namespace App\Services\Payments;

use App\Exceptions\BusinessRuleException;
use App\Models\CompanyPaymentCredential;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Appels à l'API SebPay v2 (https://app.sebpay.africa/fr/docs).
 */
class SebpayClient
{
    private const UNAVAILABLE = 'SebPay est momentanément indisponible. Réessayez dans un instant.';

    /**
     * Écart maximal accepté entre l'horodatage d'un webhook et l'heure du serveur.
     */
    private const WEBHOOK_TOLERANCE_SECONDS = 300;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createCheckout(CompanyPaymentCredential $credentials, array $payload): array
    {
        return $this->data($this->send(fn () => $this->http($credentials)->post('checkout/sessions', $payload)));
    }

    /**
     * Lit une session. SebPay revérifie auprès de l'opérateur un paiement en attente.
     *
     * @return array<string, mixed>
     */
    public function checkout(CompanyPaymentCredential $credentials, string $reference): array
    {
        return $this->data($this->send(fn () => $this->http($credentials)->get('checkout/sessions/'.rawurlencode($reference))));
    }

    /**
     * Vérifie les clés : SebPay contrôle toujours une clé secrète envoyée.
     */
    public function assertValidKeys(CompanyPaymentCredential $credentials): void
    {
        $response = $this->send(fn () => $this->http($credentials)->get('operators', ['country' => 'BF']));

        if (in_array($response->status(), [401, 403], true)) {
            throw new BusinessRuleException('SebPay refuse ces clés. Vérifiez la clé publique et la clé secrète.');
        }

        $this->data($response);
    }

    /**
     * En-tête « t=<horodatage>,v1=<HMAC-SHA256 de "t.corps brut"> », avec deux
     * valeurs v1 pendant le remplacement du secret.
     */
    public function hasValidSignature(string $secret, string $rawBody, string $header): bool
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($name === 't') {
                $timestamp = $value;
            } elseif ($name === 'v1') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || ! ctype_digit($timestamp)
            || abs(now()->getTimestamp() - (int) $timestamp) > self::WEBHOOK_TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    private function http(CompanyPaymentCredential $credentials): PendingRequest
    {
        return Http::baseUrl(config($credentials->isSandbox() ? 'services.sebpay.sandbox_url' : 'services.sebpay.live_url'))
            ->withHeaders([
                'X-Public-Key' => $credentials->public_key,
                'X-Secret-Key' => $credentials->secret_key,
            ])
            ->acceptJson()
            // SebPay attend la réponse à son webhook moins de 10 secondes.
            ->connectTimeout(4)
            ->timeout(8);
    }

    /**
     * @param  callable(): Response  $request
     */
    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $exception) {
            Log::warning('SebPay injoignable', ['error' => $exception->getMessage()]);

            throw new BusinessRuleException(self::UNAVAILABLE);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function data(Response $response): array
    {
        $data = $response->json('data');

        if ($response->successful() && $response->json('success') !== false && is_array($data)) {
            return $data;
        }

        $code = $response->json('errors.code');

        Log::warning('Requête SebPay refusée', [
            'status' => $response->status(),
            'code' => $code,
            'message' => $response->json('message'),
        ]);

        throw new BusinessRuleException(match (true) {
            $code === 'AMOUNT_TOO_LOW' => 'Le montant est inférieur au minimum accepté par SebPay.',
            in_array($response->status(), [401, 403], true) => 'Le compte SebPay du centre n’est pas opérationnel. Contactez le centre.',
            default => self::UNAVAILABLE,
        });
    }
}
