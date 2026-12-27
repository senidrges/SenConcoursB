<?php

namespace App\Services\Payments;

use App\Enums\PaymentProvider;
use App\Enums\PaymentTargetType;
use App\Enums\SessionStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Company;
use App\Models\CompanyPaymentCredential;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Paiement automatique par la page hébergée SebPay :
 *  1. initiate() : crée la session SebPay et renvoie l'adresse de la page
 *  2. sync()     : relit la session chez SebPay, qui fait seule foi. Appelé au
 *                  retour du candidat, par le webhook et par la tâche planifiée.
 */
class SebpayCheckout
{
    public const NETWORK = 'SebPay';

    private const CURRENCY = 'XOF';

    /**
     * Une session dure 30 minutes, mais un paiement lancé avant peut aboutir
     * après : on la relit un peu plus longtemps, même annulée côté candidat.
     */
    private const FOLLOW_UP_HOURS = 2;

    public function __construct(private SebpayClient $client, private PaymentRules $rules) {}

    /**
     * @param  array{company_id: string, target_type: string, target_id: string}  $data
     */
    public function initiate(User $user, array $data): Paiement
    {
        $company = Company::findOrFail($data['company_id']);
        $credentials = $this->credentials($company->id);

        if ($credentials === null || ! $company->acceptsPaymentProvider(PaymentProvider::Sebpay)) {
            throw new BusinessRuleException('Le paiement SebPay n’est pas activé pour ce centre.');
        }

        $targetType = PaymentTargetType::from($data['target_type']);

        // Avant tout nouveau paiement : la session précédente a pu être payée.
        $previous = $this->rules->paymentsFor($user, $targetType, $data['target_id'])
            ->where('provider', PaymentProvider::Sebpay->value)
            ->whereIn('session_status', SessionStatus::open())
            ->latest()
            ->first();

        if ($previous !== null) {
            $previous = $this->sync($previous);
        }

        $amount = $this->rules->amountDue($user, $targetType, $data);

        if ($previous !== null && in_array($previous->session_status, SessionStatus::open(), true)) {
            if (($previous->auto_check_result['transaction_status'] ?? null) === 'pending') {
                throw new BusinessRuleException('Un paiement est déjà en cours de confirmation. Patientez quelques instants.');
            }

            if ($previous->montant_requis === $amount && $previous->expires_at?->isAfter(now()->addMinutes(5))) {
                return $previous;
            }
        }

        $paiement = Paiement::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'target_type' => $targetType,
            'target_id' => $data['target_id'],
            'network' => self::NETWORK,
            'phone_number' => $user->phone ?? '',
            'montant_requis' => $amount,
            'session_status' => SessionStatus::Initiated,
            'provider' => PaymentProvider::Sebpay->value,
            'expires_at' => now()->addMinutes(30),
        ]);

        try {
            $callbackUrl = route('webhooks.sebpay', $company);

            $session = $this->client->createCheckout($credentials, array_filter([
                'amount' => $amount,
                'currency' => self::CURRENCY,
                'external_reference' => $paiement->id,
                'redirect_url' => route('payments.return'),
                'cancel_url' => route('payments.return'),
                // SebPay refuse une adresse locale ; la relecture prend alors le relais.
                'callback_url' => str_starts_with($callbackUrl, 'https://') ? $callbackUrl : null,
                'description' => mb_substr($paiement->targetName(), 0, 255),
                'customer_name' => $user->full_name,
                'customer_email' => $user->email,
            ]));
        } catch (BusinessRuleException $exception) {
            $paiement->delete();

            throw $exception;
        }

        DB::transaction(function () use ($user, $targetType, $data, $paiement, $session): void {
            $this->rules->cancelOpenSessions($user, $targetType, $data['target_id'], $paiement->id);

            $paiement->update([
                'session_status' => SessionStatus::AwaitingProof,
                'provider_reference' => $session['id'],
                'checkout_url' => $session['checkout_url'],
                'expires_at' => isset($session['expires_at']) ? Carbon::parse($session['expires_at']) : $paiement->expires_at,
            ]);
        });

        return $paiement;
    }

    /**
     * Aligne le paiement sur l'état réel de la session SebPay. Peut être appelé
     * plusieurs fois, y compris en même temps.
     */
    public function sync(Paiement $paiement): Paiement
    {
        if ($paiement->session_status === SessionStatus::Validated || $paiement->provider_reference === null) {
            return $paiement;
        }

        $credentials = $this->credentials($paiement->company_id)
            ?? throw new BusinessRuleException('Le compte SebPay du centre n’est plus configuré. Contactez le centre.');

        $session = $this->client->checkout($credentials, $paiement->provider_reference);

        return DB::transaction(function () use ($paiement, $session): Paiement {
            $paiement = Paiement::query()->lockForUpdate()->findOrFail($paiement->id);

            // En vérification ou rejeté : la décision revient à un administrateur.
            if (in_array($paiement->session_status, [
                SessionStatus::Validated, SessionStatus::PendingVerification, SessionStatus::Rejected,
            ], true)) {
                return $paiement;
            }

            $transactionStatus = $session['transaction_status'] ?? null;

            if ($transactionStatus === 'approved') {
                return $this->markPaid($paiement, $session);
            }

            if (! in_array($paiement->session_status, SessionStatus::open(), true)) {
                return $paiement;
            }

            $paiement->update(['auto_check_result' => [
                ...($paiement->auto_check_result ?? []),
                'transaction_status' => $transactionStatus,
            ]]);

            if (($session['status'] ?? null) === 'expired' && $transactionStatus !== 'pending') {
                $this->rules->markExpired($paiement);
            }

            return $paiement;
        });
    }

    /**
     * Annulation par le candidat, impossible si l'argent est peut-être déjà parti.
     */
    public function cancel(Paiement $paiement): Paiement
    {
        $paiement = $this->sync($paiement);

        if (in_array($paiement->session_status, SessionStatus::open(), true)) {
            if (($paiement->auto_check_result['transaction_status'] ?? null) === 'pending') {
                throw new BusinessRuleException('Ce paiement est en cours de confirmation et ne peut pas être annulé.');
            }

            $paiement->update(['session_status' => SessionStatus::Cancelled]);
        }

        return $paiement;
    }

    /**
     * Rattrape les webhooks perdus et fait expirer les sessions abandonnées.
     */
    public function syncPending(): int
    {
        $synced = 0;

        Paiement::query()
            ->where('provider', PaymentProvider::Sebpay->value)
            ->whereNotNull('provider_reference')
            ->where(fn (Builder $query) => $query
                ->whereIn('session_status', SessionStatus::open())
                ->orWhere(fn (Builder $query) => $query
                    ->whereIn('session_status', [SessionStatus::Cancelled, SessionStatus::Expired])
                    ->where('created_at', '>', now()->subHours(self::FOLLOW_UP_HOURS))))
            ->lazyById(100)
            ->each(function (Paiement $paiement) use (&$synced): void {
                try {
                    $this->sync($paiement);
                    $synced++;
                } catch (BusinessRuleException) {
                    // Déjà journalisé ; nouvel essai au prochain passage, sauf session
                    // devenue illisible (clés du centre remplacées ou supprimées).
                    if (in_array($paiement->session_status, SessionStatus::open(), true)
                        && $paiement->expires_at?->isBefore(now()->subDay())) {
                        $this->rules->markExpired($paiement);
                    }
                }
            });

        return $synced;
    }

    /**
     * L'argent est reçu : l'accès s'ouvre, même si la session avait été annulée
     * ou avait expiré ici. En cas d'anomalie, le centre tranche.
     *
     * @param  array<string, mixed>  $session
     */
    private function markPaid(Paiement $paiement, array $session): Paiement
    {
        $flags = [];

        if (($session['external_reference'] ?? null) !== $paiement->id) {
            $flags[] = 'reference_mismatch';
        }

        if ((int) round((float) ($session['amount'] ?? 0)) !== $paiement->montant_requis
            || ($session['currency'] ?? null) !== self::CURRENCY) {
            $flags[] = 'amount_mismatch';
        }

        $accessUntil = null;

        try {
            $accessUntil = $this->rules->accessUntil($paiement);
        } catch (BusinessRuleException) {
            $flags[] = 'session_closed';
        }

        $received = [
            'montant_paye' => (int) round((float) ($session['amount'] ?? 0)),
            'numero_transaction' => $session['transaction_id'] ?? null,
            'motif_rejet' => null,
            'deleted_by_user' => false,
            'deleted_at' => null,
            'auto_check_result' => [
                ...($paiement->auto_check_result ?? []),
                'transaction_status' => 'approved',
                'check_passed' => $flags === [],
                'flags' => $flags,
                'checked_at' => now()->toIso8601String(),
            ],
        ];

        if ($flags !== []) {
            Log::warning('Paiement SebPay à vérifier', ['paiement' => $paiement->id, 'flags' => $flags]);
            $paiement->update([...$received, 'session_status' => SessionStatus::PendingVerification]);
            $this->rules->notifyToReview($paiement);

            return $paiement;
        }

        $paiement->update([
            ...$received,
            'session_status' => SessionStatus::Validated,
            'access_until' => $accessUntil,
            'validated_at' => now(),
        ]);
        $this->rules->notifyValidated($paiement);

        return $paiement;
    }

    private function credentials(string $companyId): ?CompanyPaymentCredential
    {
        return CompanyPaymentCredential::query()
            ->where('company_id', $companyId)
            ->where('provider', PaymentProvider::Sebpay)
            ->first();
    }
}
