<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\InscriptionResource;
use App\Models\CandidateInscription;
use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Inscriptions du candidat connecté dans les entreprises de préparation.
 */
class InscriptionController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $inscriptions = $request->user()->inscriptions()
            ->with('company')
            ->where('is_active', true)
            ->oldest()
            ->get();

        return InscriptionResource::collection($inscriptions);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['company_id' => ['required', 'uuid']]);

        $company = Company::query()->where('is_active', true)->findOrFail($data['company_id']);

        $inscription = CandidateInscription::firstOrNew([
            'user_id' => $request->user()->id,
            'company_id' => $company->id,
        ]);

        if ($inscription->exists && $inscription->is_active) {
            throw new BusinessRuleException('Vous êtes déjà inscrit dans cette entreprise.', 409);
        }

        $inscription->is_active = true;
        $inscription->save();

        return InscriptionResource::make($inscription->load('company'))->response()->setStatusCode(201);
    }

    public function destroy(Request $request, CandidateInscription $inscription): JsonResponse
    {
        abort_unless($inscription->user_id === $request->user()->id, 403);

        $inscription->update(['is_active' => false]);

        return response()->json(null, 204);
    }
}
