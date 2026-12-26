<?php

namespace App\Services;

use App\Enums\PricingMode;
use App\Models\CandidateInscription;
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
    public function __construct(private SujetAccess $sujetAccess) {}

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
     * Catalogue des entreprises où le candidat est inscrit, pour le cache
     * hors-ligne de l'application : tous les éléments actifs, et le verdict
     * d'accès de chaque sujet (seuls les sujets accessibles, gratuits ou
     * payés, seront envoyés avec leur contenu).
     *
     * @return array{
     *     inscriptions: Collection<int, CandidateInscription>,
     *     paiements: Collection<int, Paiement>,
     *     formations: Collection<int, Formation>,
     *     formation_concours: \Illuminate\Support\Collection<int, object>,
     *     concours: Collection<int, Concours>,
     *     matieres: Collection<int, Matiere>,
     *     sujets: Collection<int, Sujet>,
     *     access: array<string, array{has_access: bool, reason: string, pricing_mode: ?string, montant_required: int}>,
     * }
     */
    public function offlinePayload(User $user): array
    {
        $inscriptions = $user->inscriptions()->with('company')->where('is_active', true)->oldest()->get();
        $companyIds = $inscriptions->pluck('company_id');

        $paiements = Paiement::query()
            ->grantingAccess()
            ->where('user_id', $user->id)
            ->whereIn('company_id', $companyIds)
            ->get();

        $formations = Formation::query()
            ->with('niveau')
            ->whereIn('company_id', $companyIds)
            ->where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();
        $links = DB::table('formation_concours')
            ->whereIn('formation_id', $formations->modelKeys())
            ->get(['formation_id', 'concours_id']);

        $concours = Concours::query()
            ->with(['typeConcours', 'ministere', 'niveau'])
            ->whereIn('company_id', $companyIds)
            ->where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();

        $matieres = Matiere::query()
            ->with('concours')
            ->whereIn('company_id', $companyIds)
            ->where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();

        $sujets = Sujet::query()
            ->whereIn('matiere_id', $matieres->modelKeys())
            ->where('is_active', true)
            ->latest()
            ->get();

        $matieresById = $matieres->keyBy('id');
        $sujets->each(fn (Sujet $sujet) => $sujet->setRelation('matiere', $matieresById->get($sujet->matiere_id)));

        return [
            'inscriptions' => $inscriptions,
            'paiements' => $paiements,
            'formations' => $formations,
            'formation_concours' => $links,
            'concours' => $concours,
            'matieres' => $matieres,
            'sujets' => $sujets,
            'access' => $this->sujetAccess->evaluateMany($sujets, $user),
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
