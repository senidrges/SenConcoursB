<?php

namespace App\Http\Controllers\Api;

use App\Enums\PricingMode;
use App\Http\Controllers\Controller;
use App\Http\Resources\FormationResource;
use App\Http\Resources\InscriptionResource;
use App\Http\Resources\MatiereResource;
use App\Http\Resources\PaiementResource;
use App\Http\Resources\SujetContentResource;
use App\Http\Resources\SujetResource;
use App\Models\Company;
use App\Models\Concours;
use App\Models\Sujet;
use App\Services\Acquisitions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * « Mes acquisitions » du candidat connecté.
 */
class AcquisitionController extends Controller
{
    public function __construct(private Acquisitions $acquisitions) {}

    public function concours(Request $request): AnonymousResourceCollection
    {
        [$company, $pricingMode] = $this->scope($request);

        $concours = $this->acquisitions->paidConcours($request->user(), $company->id, $pricingMode)
            ->when($request->query('niveau_id'), fn ($items, $niveauId) => $items->where('niveau_id', $niveauId)->values());

        return JsonResource::collection($concours);
    }

    public function niveaux(Request $request): AnonymousResourceCollection
    {
        [$company, $pricingMode] = $this->scope($request);

        return JsonResource::collection($this->acquisitions->paidNiveaux($request->user(), $company->id, $pricingMode));
    }

    public function matieres(Request $request): AnonymousResourceCollection
    {
        $company = $this->company($request);

        return MatiereResource::collection($this->acquisitions->paidMatieres($request->user(), $company->id));
    }

    public function sujets(Request $request): AnonymousResourceCollection
    {
        $company = $this->company($request);

        return SujetResource::collection($this->acquisitions->paidSujets($request->user(), $company->id));
    }

    /**
     * Matières actives d'un concours.
     */
    public function matieresOfConcours(Concours $concours): AnonymousResourceCollection
    {
        Gate::authorize('view', $concours);

        return MatiereResource::collection(
            $concours->matieres()->where('is_active', true)->orderBy('display_order')->orderBy('name')->get()
        );
    }

    /**
     * Catalogue des entreprises du candidat pour le mode hors-ligne : le
     * contenu n'est inclus que pour les sujets accessibles (gratuits ou payés).
     *
     * @return array<string, mixed>
     */
    public function offline(Request $request): array
    {
        $payload = $this->acquisitions->offlinePayload($request->user());

        return [
            'inscriptions' => InscriptionResource::collection($payload['inscriptions']),
            'paiements' => PaiementResource::collection($payload['paiements']),
            'formations' => FormationResource::collection($payload['formations']),
            'formation_concours' => $payload['formation_concours'],
            'concours' => $payload['concours'],
            'matieres' => MatiereResource::collection($payload['matieres']),
            'sujets' => $payload['sujets']->map(function (Sujet $sujet) use ($payload, $request): array {
                $access = $payload['access'][$sujet->id];
                $resource = $access['has_access'] ? SujetContentResource::make($sujet) : SujetResource::make($sujet);

                return [...$resource->resolve($request), 'access' => $access];
            }),
        ];
    }

    /**
     * @return array{Company, PricingMode}
     */
    private function scope(Request $request): array
    {
        $request->validate(['pricing_mode' => ['required', Rule::enum(PricingMode::class)]]);

        return [$this->company($request), PricingMode::from($request->query('pricing_mode'))];
    }

    private function company(Request $request): Company
    {
        $request->validate(['company_id' => ['required', 'uuid']]);

        $company = Company::findOrFail($request->query('company_id'));
        Gate::authorize('viewContent', $company);

        return $company;
    }
}
