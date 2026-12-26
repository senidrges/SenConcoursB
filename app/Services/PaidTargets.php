<?php

namespace App\Services;

use App\Enums\PaymentTargetType;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Cibles payées (paiements validés et non expirés) d'un candidat, regroupées par type.
 */
final readonly class PaidTargets
{
    /**
     * @param  Collection<int, string>  $concoursIds
     * @param  Collection<int, string>  $formationIds
     * @param  Collection<int, string>  $sujetIds
     */
    public function __construct(
        public Collection $concoursIds,
        public Collection $formationIds,
        public Collection $sujetIds,
    ) {}

    public static function forUser(User $user, ?string $companyId = null): self
    {
        $paiements = Paiement::query()
            ->grantingAccess()
            ->where('user_id', $user->id)
            ->when($companyId, fn ($query) => $query->where('company_id', $companyId))
            ->get(['target_type', 'target_id']);

        $idsOf = fn (PaymentTargetType $type): Collection => $paiements
            ->where('target_type', $type)
            ->pluck('target_id')
            ->unique()
            ->values();

        return new self(
            $idsOf(PaymentTargetType::Concours),
            $idsOf(PaymentTargetType::Formation),
            $idsOf(PaymentTargetType::Sujet),
        );
    }
}
