<?php

namespace App\Services\Payments;

use App\Enums\NotificationType;
use App\Enums\PaymentTargetType;
use App\Enums\SessionStatus;
use App\Enums\UserRole;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\PreparationController;
use App\Models\Concours;
use App\Models\Formation;
use App\Models\Paiement;
use App\Models\Sujet;
use App\Models\User;
use App\Services\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Règles communes à tous les modes de paiement.
 */
class PaymentRules
{
    public function __construct(private Notifier $notifier) {}

    /**
     * Montant à payer, après vérification que le contenu est bien à vendre à ce candidat.
     *
     * @param  array{company_id: string, target_id: string}  $data
     */
    public function amountDue(User $user, PaymentTargetType $targetType, array $data): int
    {
        $amount = $this->requiredAmount($targetType, $data['target_id'], $data['company_id']);

        if ($amount <= 0) {
            throw new BusinessRuleException('Ce contenu est gratuit, aucun paiement n’est nécessaire.');
        }

        $alreadyPaid = $this->paymentsFor($user, $targetType, $data['target_id'])->grantingAccess()->exists();

        if ($alreadyPaid || $user->free_access) {
            throw new BusinessRuleException('Vous avez déjà accès à ce contenu.');
        }

        return $amount;
    }

    /**
     * @return Builder<Paiement>
     */
    public function paymentsFor(User $user, PaymentTargetType $targetType, string $targetId): Builder
    {
        return Paiement::query()
            ->where('user_id', $user->id)
            ->where('target_type', $targetType)
            ->where('target_id', $targetId);
    }

    public function cancelOpenSessions(User $user, PaymentTargetType $targetType, string $targetId, ?string $exceptId = null): void
    {
        $this->paymentsFor($user, $targetType, $targetId)
            ->whereIn('session_status', SessionStatus::open())
            ->when($exceptId, fn (Builder $query, string $id) => $query->whereKeyNot($id))
            ->get()
            ->each(fn (Paiement $open) => $open->update(['session_status' => SessionStatus::Cancelled]));
    }

    public function markExpired(Paiement $paiement): void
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

    public function notifyValidated(Paiement $paiement): void
    {
        $this->notifier->send(
            [$paiement->user_id],
            NotificationType::PaymentValidated,
            'Paiement validé',
            sprintf('Votre accès à « %s » est débloqué.', $paiement->targetName()),
            ['paiementId' => $paiement->id],
        );
    }

    public function notifyToReview(Paiement $paiement): void
    {
        $this->notifier->send(
            $this->managerIds($paiement->company_id),
            NotificationType::PaymentSubmitted,
            'Nouveau paiement à vérifier',
            sprintf('%s FCFA reçus pour « %s ».', number_format($paiement->montant_paye, 0, ',', ' '), $paiement->targetName()),
            ['paiementId' => $paiement->id],
        );
    }

    /**
     * La préparation est payée pour une session. Tant que sa date de fin n'est
     * pas connue, l'accès reste ouvert ; {@see PreparationController::update()}
     * la reporte sur les accès en cours. Les autres contenus sont sans limite.
     */
    public function accessUntil(Paiement $paiement): ?Carbon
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
