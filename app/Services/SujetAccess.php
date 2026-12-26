<?php

namespace App\Services;

use App\Enums\PricingMode;
use App\Models\Concours;
use App\Models\Sujet;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Détermine si un utilisateur peut consulter le contenu d'un sujet.
 *
 * Centre dont la préparation annuelle est activée :
 *  - compte à accès offert                       → libre
 *  - sujet de la préparation                     → paiement en cours de validité
 *  - sujet vendu à part                          → paiement du sujet
 *
 * Autres centres (anciennes règles) :
 *  - matière sans concours, ou concours gratuit                → libre
 *  - par_sujet : sujet à 0 hors formation                      → libre
 *  - par_sujet : paiement validé du sujet                      → payé
 *  - par_concours : paiement validé du concours                → payé
 *  - toute formation payée contenant le concours               → payé
 *  - héritage : paiement « formation » dont la cible est la matière
 *
 * @phpstan-type AccessResult array{
 *     has_access: bool,
 *     reason: 'free'|'free_account'|'staff'|'paid_sujet'|'paid_concours'|'paid_formation'|'paid_matiere_legacy'|'locked',
 *     pricing_mode: ?string,
 *     montant_required: int,
 * }
 */
class SujetAccess
{
    /**
     * @return AccessResult
     */
    public function evaluate(Sujet $sujet, User $user, ?PaidTargets $paid = null): array
    {
        $sujet->loadMissing(['matiere.concours', 'company.preparationConcours']);

        return $this->decide(
            $sujet,
            $user,
            fn (): PaidTargets => $paid ??= PaidTargets::forUser($user),
            fn (Concours $concours): bool => $this->isBundledInFormation($concours),
            fn (PaidTargets $paid, Concours $concours): bool => DB::table('formation_concours')
                ->whereIn('formation_id', $paid->formationIds)
                ->where('concours_id', $concours->id)
                ->exists(),
        );
    }

    /**
     * Évalue l'accès à plusieurs sujets avec un nombre constant de requêtes.
     *
     * @param  Collection<int, Sujet>  $sujets
     * @return array<string, AccessResult> verdicts indexés par identifiant de sujet
     */
    public function evaluateMany(Collection $sujets, User $user): array
    {
        $sujets->loadMissing(['matiere.concours', 'company.preparationConcours']);

        $paid = PaidTargets::forUser($user);
        $concoursIds = $sujets->pluck('matiere.concours_id')->filter()->unique()->values();

        $bundledConcoursIds = DB::table('formation_concours')
            ->whereIn('concours_id', $concoursIds)
            ->pluck('concours_id')
            ->flip();

        $coveredConcoursIds = $paid->formationIds->isEmpty()
            ? collect()
            : DB::table('formation_concours')
                ->whereIn('formation_id', $paid->formationIds)
                ->pluck('concours_id')
                ->flip();

        return $sujets->mapWithKeys(fn (Sujet $sujet): array => [
            $sujet->id => $this->decide(
                $sujet,
                $user,
                fn (): PaidTargets => $paid,
                fn (Concours $concours): bool => $bundledConcoursIds->has($concours->id),
                fn (PaidTargets $paid, Concours $concours): bool => $coveredConcoursIds->has($concours->id),
            ),
        ])->all();
    }

    public function hasAccess(Sujet $sujet, User $user): bool
    {
        return $this->evaluate($sujet, $user)['has_access'];
    }

    /**
     * @param  Closure(): PaidTargets  $paidTargets
     * @param  Closure(Concours): bool  $isBundledInFormation
     * @param  Closure(PaidTargets, Concours): bool  $isCoveredByPaidFormation
     * @return AccessResult
     */
    private function decide(
        Sujet $sujet,
        User $user,
        Closure $paidTargets,
        Closure $isBundledInFormation,
        Closure $isCoveredByPaidFormation,
    ): array {
        $concours = $sujet->matiere?->concours;
        $pricingMode = $concours?->pricing_mode;

        if ($user->isStaffOf($sujet->company_id)) {
            return $this->result(true, 'staff', $pricingMode, 0);
        }

        if ($preparation = $sujet->company?->preparationConcours) {
            return $this->decideForPreparation($sujet, $user, $preparation, $paidTargets);
        }

        if ($concours === null || $pricingMode === PricingMode::Gratuit) {
            return $this->result(true, 'free', $pricingMode, 0);
        }

        $isFreeSujetInFormation = false;

        if ($pricingMode === PricingMode::ParSujet && $sujet->montant === 0) {
            if (! $isBundledInFormation($concours)) {
                return $this->result(true, 'free', $pricingMode, 0);
            }

            $isFreeSujetInFormation = true;
        }

        $paid = $paidTargets();

        if ($pricingMode === PricingMode::ParSujet && $paid->sujetIds->contains($sujet->id)) {
            return $this->result(true, 'paid_sujet', $pricingMode, $sujet->montant);
        }

        if ($pricingMode === PricingMode::ParConcours && $paid->concoursIds->contains($concours->id)) {
            return $this->result(true, 'paid_concours', $pricingMode, $concours->montant);
        }

        if ($paid->formationIds->isNotEmpty()) {
            if ($isCoveredByPaidFormation($paid, $concours)) {
                return $this->result(true, 'paid_formation', $pricingMode, $concours->montant);
            }

            if ($paid->formationIds->contains($sujet->matiere_id)) {
                return $this->result(true, 'paid_matiere_legacy', $pricingMode, $concours->montant);
            }
        }

        if ($isFreeSujetInFormation) {
            return $this->result(false, 'locked', PricingMode::ParFormation, 0);
        }

        $montantRequired = $pricingMode === PricingMode::ParSujet ? $sujet->montant : $concours->montant;

        return $this->result(false, 'locked', $pricingMode, $montantRequired);
    }

    /**
     * @param  Closure(): PaidTargets  $paidTargets
     * @return AccessResult
     */
    private function decideForPreparation(Sujet $sujet, User $user, Concours $preparation, Closure $paidTargets): array
    {
        $mode = $sujet->is_preparation ? PricingMode::ParConcours : PricingMode::ParSujet;

        if ($user->free_access) {
            return $this->result(true, 'free_account', $mode, 0);
        }

        if ($sujet->is_preparation) {
            $hasPaid = $paidTargets()->concoursIds->contains($preparation->id);

            return $this->result($hasPaid, $hasPaid ? 'paid_concours' : 'locked', $mode, $preparation->montant);
        }

        if ($sujet->montant === 0) {
            return $this->result(true, 'free', $mode, 0);
        }

        $hasPaid = $paidTargets()->sujetIds->contains($sujet->id);

        return $this->result($hasPaid, $hasPaid ? 'paid_sujet' : 'locked', $mode, $sujet->montant);
    }

    private function isBundledInFormation(Concours $concours): bool
    {
        return DB::table('formation_concours')->where('concours_id', $concours->id)->exists();
    }

    /**
     * @return AccessResult
     */
    private function result(bool $hasAccess, string $reason, ?PricingMode $pricingMode, int $montantRequired): array
    {
        return [
            'has_access' => $hasAccess,
            'reason' => $reason,
            'pricing_mode' => $pricingMode?->value,
            'montant_required' => $montantRequired,
        ];
    }
}
