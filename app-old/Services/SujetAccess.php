<?php

namespace App\Services;

use App\Enums\PricingMode;
use App\Models\Concours;
use App\Models\Sujet;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Détermine si un utilisateur peut consulter le contenu d'un sujet.
 *
 * Règles :
 *  - matière sans concours, ou concours gratuit                → libre
 *  - par_sujet : sujet à 0 hors formation                      → libre
 *  - par_sujet : paiement validé du sujet                      → payé
 *  - par_concours : paiement validé du concours                → payé
 *  - toute formation payée contenant le concours               → payé
 *  - héritage : paiement « formation » dont la cible est la matière
 *
 * @phpstan-type AccessResult array{
 *     has_access: bool,
 *     reason: 'free'|'staff'|'paid_sujet'|'paid_concours'|'paid_formation'|'paid_matiere_legacy'|'locked',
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
        $sujet->loadMissing('matiere.concours');
        $concours = $sujet->matiere?->concours;
        $pricingMode = $concours?->pricing_mode;

        if ($user->isStaffOf($sujet->company_id)) {
            return $this->result(true, 'staff', $pricingMode, 0);
        }

        if ($concours === null || $pricingMode === PricingMode::Gratuit) {
            return $this->result(true, 'free', $pricingMode, 0);
        }

        $isFreeSujetInFormation = false;

        if ($pricingMode === PricingMode::ParSujet && $sujet->montant === 0) {
            if (! $this->isBundledInFormation($concours)) {
                return $this->result(true, 'free', $pricingMode, 0);
            }

            $isFreeSujetInFormation = true;
        }

        $paid ??= PaidTargets::forUser($user);

        if ($pricingMode === PricingMode::ParSujet && $paid->sujetIds->contains($sujet->id)) {
            return $this->result(true, 'paid_sujet', $pricingMode, $sujet->montant);
        }

        if ($pricingMode === PricingMode::ParConcours && $paid->concoursIds->contains($concours->id)) {
            return $this->result(true, 'paid_concours', $pricingMode, $concours->montant);
        }

        if ($paid->formationIds->isNotEmpty()) {
            $isCoveredByFormation = DB::table('formation_concours')
                ->whereIn('formation_id', $paid->formationIds)
                ->where('concours_id', $concours->id)
                ->exists();

            if ($isCoveredByFormation) {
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

    public function hasAccess(Sujet $sujet, User $user): bool
    {
        return $this->evaluate($sujet, $user)['has_access'];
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
