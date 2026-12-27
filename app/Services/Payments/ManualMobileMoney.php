<?php

namespace App\Services\Payments;

use App\Enums\NotificationType;
use App\Enums\PaymentNetwork;
use App\Enums\PaymentProvider;
use App\Enums\PaymentTargetType;
use App\Enums\SessionStatus;
use App\Enums\UserRole;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\PreparationController;
use App\Models\Company;
use App\Models\CompanyMobileMoney;
use App\Models\Concours;
use App\Models\Formation;
use App\Models\Paiement;
use App\Models\Sujet;
use App\Models\User;
use App\Services\Notifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cycle de vie d'un paiement Mobile Money manuel :
 *  1. initiate()    : session « awaiting_proof » + numéros marchands
 *  2. submitProof() : contrôle anti-doublon, montant, puis « pending_verification »
 *  3. validate() / reject() par un administrateur de l'entreprise
 */
class ManualMobileMoney
{
    public const PROVIDER = 'manual_momo';

    public function __construct(private Notifier $notifier) {}

    /**
     * @param  array{company_id: string, target_type: string, target_id: string, network: string, phone_number: string}  $data
     * @return array{paiement: Paiement, mobile_money_numbers: Collection<int, CompanyMobileMoney>, message: string}
     */
    public function initiate(User $user, array $data): array
    {
        if (! Company::findOrFail($data['company_id'])->acceptsPaymentProvider(PaymentProvider::ManualMomo)) {
            throw new BusinessRuleException('Le paiement manuel n’est pas activé pour ce centre.');
        }

        $targetType = PaymentTargetType::from($data['target_type']);
        $montantRequis = $this->requiredAmount($targetType, $data['target_id'], $data['company_id']);

        if ($montantRequis <= 0) {
            throw new BusinessRuleException('Ce contenu est gratuit, aucun paiement n’est nécessaire.');
        }

        $alreadyPaid = Paiement::query()
            ->grantingAccess()
            ->where('user_id', $user->id)
            ->where('target_type', $targetType)
            ->where('target_id', $data['target_id'])
            ->exists();

        if ($alreadyPaid || $user->free_access) {
            throw new BusinessRuleException('Vous avez déjà accès à ce contenu.');
        }

        $paiement = DB::transaction(function () use ($user, $data, $targetType, $montantRequis): Paiement {
            Paiement::query()
                ->where('user_id', $user->id)
                ->where('target_type', $targetType)
                ->where('target_id', $data['target_id'])
                ->whereIn('session_status', SessionStatus::open())
                ->get()
                ->each(fn (Paiement $open) => $open->update(['session_status' => SessionStatus::Cancelled]));

            return Paiement::create([
                'user_id' => $user->id,
                'company_id' => $data['company_id'],
                'target_type' => $targetType,
                'target_id' => $data['target_id'],
                'network' => $data['network'],
                'phone_number' => $data['phone_number'],
                'montant_requis' => $montantRequis,
                'session_status' => SessionStatus::AwaitingProof,
                'provider' => self::PROVIDER,
                'expires_at' => now()->addMinutes(config('concours.payment_session_ttl_minutes')),
            ]);
        });

        $numbers = CompanyMobileMoney::query()
            ->where('company_id', $data['company_id'])
            ->where('is_active', true)
            ->orderBy('network')
            ->get();

        $networkNumbers = $numbers->where('network', PaymentNetwork::tryFrom($data['network']))->values();

        return [
            'paiement' => $paiement->refresh(),
            'mobile_money_numbers' => $networkNumbers->isNotEmpty() ? $networkNumbers : $numbers,
            'message' => sprintf(
                'Envoyez %s FCFA via %s au numéro ci-dessous, puis saisissez l’ID de transaction reçu par SMS.',
                number_format($montantRequis, 0, ',', ' '),
                $data['network'],
            ),
        ];
    }

    public function submitProof(Paiement $paiement, string $transactionId, string $phoneNumber, int $montantPaye): Paiement
    {
        $transactionId = trim($transactionId);
        $paiement->refresh();

        if (in_array($paiement->session_status, SessionStatus::open(), true) && $paiement->expires_at?->isPast()) {
            $this->markExpired($paiement);

            throw new BusinessRuleException('La session de paiement a expiré. Veuillez recommencer.');
        }

        $paiement = DB::transaction(function () use ($paiement, $transactionId, $phoneNumber, $montantPaye): Paiement {
            $paiement = Paiement::query()->lockForUpdate()->findOrFail($paiement->id);

            if (! in_array($paiement->session_status, SessionStatus::open(), true)) {
                throw new BusinessRuleException('Cette session de paiement n’est plus active.');
            }

            $duplicate = Paiement::query()
                ->whereKeyNot($paiement->id)
                ->whereRaw('UPPER(numero_transaction) = ?', [mb_strtoupper($transactionId)])
                ->whereIn('session_status', [SessionStatus::PendingVerification, SessionStatus::Validated])
                ->first(['id']);

            $proof = [
                'numero_transaction' => $transactionId,
                'phone_number' => $phoneNumber,
                'montant_paye' => $montantPaye,
            ];

            if ($duplicate !== null) {
                $message = 'Cet ID de transaction a déjà été utilisé pour un autre paiement.';

                $paiement->update([
                    ...$proof,
                    'session_status' => SessionStatus::Rejected,
                    'motif_rejet' => $message,
                    'auto_check_result' => [
                        'reason' => 'duplicate_transaction',
                        'message' => $message,
                        'duplicate_paiement_id' => $duplicate->id,
                        'auto_rejected_at' => now()->toIso8601String(),
                    ],
                ]);

                return $paiement;
            }

            $flags = $montantPaye < $paiement->montant_requis ? ['insufficient_amount'] : [];

            $paiement->update([
                ...$proof,
                'session_status' => SessionStatus::PendingVerification,
                'auto_check_result' => [
                    'check_passed' => $flags === [],
                    'flags' => $flags,
                    'checked_at' => now()->toIso8601String(),
                ],
            ]);

            return $paiement;
        });

        if ($paiement->session_status === SessionStatus::PendingVerification) {
            $this->notifier->send(
                $this->managerIds($paiement->company_id),
                NotificationType::PaymentSubmitted,
                'Nouveau paiement à vérifier',
                sprintf('%s FCFA reçus pour « %s ».', number_format($paiement->montant_paye, 0, ',', ' '), $paiement->targetName()),
                ['paiementId' => $paiement->id],
            );
        }

        return $paiement;
    }

    public function validate(Paiement $paiement, User $admin): Paiement
    {
        if ($paiement->session_status !== SessionStatus::PendingVerification) {
            throw new BusinessRuleException(
                'Validation impossible : le candidat doit d’abord soumettre la preuve de paiement, ou le paiement est déjà traité.'
            );
        }

        $paiement->update([
            'session_status' => SessionStatus::Validated,
            'access_until' => $this->accessUntil($paiement),
            'validated_by' => $admin->id,
            'validated_at' => now(),
        ]);

        $this->notifier->send(
            [$paiement->user_id],
            NotificationType::PaymentValidated,
            'Paiement validé',
            sprintf('Votre accès à « %s » est débloqué.', $paiement->targetName()),
            ['paiementId' => $paiement->id],
        );

        return $paiement;
    }

    public function reject(Paiement $paiement, User $admin, string $motif): Paiement
    {
        if (! in_array($paiement->session_status, SessionStatus::rejectable(), true)) {
            throw new BusinessRuleException('Paiement introuvable ou déjà traité.');
        }

        $paiement->update([
            'session_status' => SessionStatus::Rejected,
            'motif_rejet' => $motif,
            'validated_by' => $admin->id,
            'validated_at' => now(),
        ]);

        $this->notifier->send(
            [$paiement->user_id],
            NotificationType::PaymentRejected,
            'Paiement rejeté',
            $motif,
            ['paiementId' => $paiement->id],
        );

        return $paiement;
    }

    public function cancel(Paiement $paiement): Paiement
    {
        if (in_array($paiement->session_status, SessionStatus::open(), true)) {
            $paiement->update(['session_status' => SessionStatus::Cancelled]);
        }

        return $paiement;
    }

    /**
     * Masque un paiement chez le candidat. Un paiement validé ou en cours de
     * vérification ne peut pas être masqué.
     */
    public function hideForCandidate(Paiement $paiement): void
    {
        if ($paiement->session_status === SessionStatus::Validated) {
            throw new BusinessRuleException('Un paiement validé ne peut pas être supprimé.');
        }

        if ($paiement->session_status === SessionStatus::PendingVerification) {
            throw new BusinessRuleException('Ce paiement est en cours de vérification et ne peut pas être supprimé.');
        }

        $paiement->update(['deleted_by_user' => true, 'deleted_at' => now()]);
    }

    /**
     * Fait expirer les sessions ouvertes dont le délai est dépassé.
     */
    public function expireStaleSessions(): int
    {
        $expired = 0;

        Paiement::query()
            ->whereIn('session_status', SessionStatus::open())
            ->where('expires_at', '<', now())
            ->each(function (Paiement $paiement) use (&$expired): void {
                $this->markExpired($paiement);
                $expired++;
            });

        return $expired;
    }

    private function markExpired(Paiement $paiement): void
    {
        $paiement->update([
            'session_status' => SessionStatus::Expired,
            'auto_check_result' => [...($paiement->auto_check_result ?? []), 'expired_at' => now()->toIso8601String()],
        ]);

        $this->notifier->send(
            [$paiement->user_id],
            NotificationType::PaymentExpired,
            'Session de paiement expirée',
            sprintf('Votre session de paiement pour « %s » a expiré.', $paiement->targetName()),
            ['paiementId' => $paiement->id],
        );
    }

    private function requiredAmount(PaymentTargetType $targetType, string $targetId, string $companyId): int
    {
        $model = match ($targetType) {
            PaymentTargetType::Concours => Concours::class,
            PaymentTargetType::Formation => Formation::class,
            PaymentTargetType::Sujet => Sujet::class,
        };

        $target = $model::query()
            ->whereKey($targetId)
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->first();

        if ($target === null) {
            throw new BusinessRuleException('Le contenu à payer est introuvable.', 404);
        }

        if ($target instanceof Concours && $target->isSessionClosed()) {
            throw new BusinessRuleException('La session est terminée. La prochaine préparation n’est pas encore ouverte.');
        }

        if ($target instanceof Sujet && $target->is_preparation && $target->company->preparation_concours_id !== null) {
            throw new BusinessRuleException('Ce sujet est inclus dans la préparation et ne se vend pas séparément.');
        }

        return $target->montant;
    }

    /**
     * La préparation est payée pour une session. Tant que sa date de fin n'est
     * pas connue, l'accès reste ouvert ; {@see PreparationController::update()}
     * la reporte sur les accès en cours. Les autres contenus sont sans limite.
     */
    private function accessUntil(Paiement $paiement): ?Carbon
    {
        if ($paiement->target_type !== PaymentTargetType::Concours
            || $paiement->company->preparation_concours_id !== $paiement->target_id) {
            return null;
        }

        $concours = $paiement->company->preparationConcours;

        if ($concours->isSessionClosed()) {
            throw new BusinessRuleException('La session est terminée : indiquez d’abord la date de fin de la nouvelle session.');
        }

        return $concours->session_ends_on?->endOfDay();
    }

    /**
     * @return Collection<int, string>
     */
    private function managerIds(string $companyId): Collection
    {
        return User::query()
            ->where('company_id', $companyId)
            ->whereIn('role', UserRole::managers())
            ->where('is_active', true)
            ->pluck('id');
    }
}
