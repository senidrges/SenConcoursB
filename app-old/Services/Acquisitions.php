<?php

namespace App\Services;

use App\Enums\PricingMode;
use App\Models\Concours;
use App\Models\Formation;
use App\Models\Matiere;
use App\Models\Niveau;
use App\Models\Paiement;
use App\Models\Sujet;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Contenus acquis par un candidat (paiements validés).
 *
 * Conventions :
 *  - target_type « concours »  : accès au concours payé
 *  - target_type « formation » : accès à tous les concours de la formation
 *    (héritage : la cible peut aussi être une matière)
 *  - target_type « sujet »     : accès au sujet seul
 */
class Acquisitions
{
    /**
     * @return Collection<int, Concours>
     */
    public function paidConcours(User $user, string $companyId, PricingMode $pricingMode): Collection
    {
        $paid = PaidTargets::forUser($user, $companyId);
        $concoursIds = $paid->concoursIds;

        if ($pricingMode === PricingMode::ParFormation) {
            $concoursIds = $concoursIds->merge($this->concoursIdsOfFormations($paid->formationIds));
        }

        if ($concoursIds->isEmpty()) {
            return new Collection;
        }

        return Concours::query()
            ->with(['typeConcours', 'ministere', 'niveau'])
            ->whereIn('id', $concoursIds->unique())
            ->where('is_active', true)
            ->when(
                $pricingMode === PricingMode::ParConcours,
                fn ($query) => $query->where('pricing_mode', PricingMode::ParConcours),
            )
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * Niveaux pour lesquels le candidat possède au moins un concours payé.
     *
     * @return \Illuminate\Support\Collection<int, Niveau>
     */
    public function paidNiveaux(User $user, string $companyId, PricingMode $pricingMode): \Illuminate\Support\Collection
    {
        return $this->paidConcours($user, $companyId, $pricingMode)
            ->pluck('niveau')
            ->filter()
            ->unique('id')
            ->sortBy([['display_order', 'asc'], ['name', 'asc']])
            ->values();
    }

    /**
     * Matières payées directement (paiements « formation » hérités).
     *
     * @return Collection<int, Matiere>
     */
    public function paidMatieres(User $user, string $companyId): Collection
    {
        $formationIds = PaidTargets::forUser($user, $companyId)->formationIds;

        return Matiere::query()
            ->with('concours')
            ->whereIn('id', $formationIds)
            ->where('is_active', true)
            ->get();
    }

    /**
     * Sujets payés à l'unité.
     *
     * @return Collection<int, Sujet>
     */
    public function paidSujets(User $user, string $companyId): Collection
    {
        $sujetIds = PaidTargets::forUser($user, $companyId)->sujetIds;

        return Sujet::query()
            ->whereIn('id', $sujetIds)
            ->where('is_active', true)
            ->get();
    }

    /**
     * Tout le contenu payé du candidat, toutes entreprises confondues, pour
     * le cache hors-ligne de l'application.
     *
     * @return array{
     *     paiements: Collection<int, Paiement>,
     *     formations: Collection<int, Formation>,
     *     formation_concours: \Illuminate\Support\Collection<int, object>,
     *     concours: Collection<int, Concours>,
     *     matieres: Collection<int, Matiere>,
     *     sujets: Collection<int, Sujet>,
     * }
     */
    public function offlinePayload(User $user): array
    {
        $paiements = Paiement::query()->validated()->where('user_id', $user->id)->get();
        $paid = PaidTargets::forUser($user);

        $formations = Formation::query()->with('niveau')->whereIn('id', $paid->formationIds)->get();
        $links = DB::table('formation_concours')
            ->whereIn('formation_id', $formations->modelKeys())
            ->get(['formation_id', 'concours_id']);

        $concoursIds = $paid->concoursIds->merge($links->pluck('concours_id'))->unique();
        $concours = Concours::query()
            ->with(['typeConcours', 'ministere', 'niveau'])
            ->whereIn('id', $concoursIds)
            ->get();

        $matieres = Matiere::query()
            ->with('concours')
            ->where(fn ($query) => $query
                ->whereIn('concours_id', $concoursIds)
                ->orWhereIn('id', $paid->formationIds))
            ->get();

        $sujets = Sujet::query()
            ->where(fn ($query) => $query
                ->whereIn('matiere_id', $matieres->modelKeys())
                ->orWhereIn('id', $paid->sujetIds))
            ->get();

        return [
            'paiements' => $paiements,
            'formations' => $formations,
            'formation_concours' => $links,
            'concours' => $concours,
            'matieres' => $matieres,
            'sujets' => $sujets,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, string>  $formationIds
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function concoursIdsOfFormations(\Illuminate\Support\Collection $formationIds): \Illuminate\Support\Collection
    {
        if ($formationIds->isEmpty()) {
            return collect();
        }

        return DB::table('formation_concours')
            ->whereIn('formation_id', $formationIds)
            ->pluck('concours_id');
    }
}
