<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentTargetType;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Concours;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Préparation annuelle d'un centre : prix, fin de session et accès du candidat.
 */
class PreparationController extends Controller
{
    /**
     * @return array<string, mixed>
     */
    public function show(Request $request): array
    {
        $company = $this->company($request);
        Gate::authorize('viewContent', $company);

        return $this->describe($company, $request->user());
    }

    /**
     * @return array<string, mixed>
     */
    public function update(Request $request): array
    {
        $company = $this->company($request);
        Gate::authorize('manage', $company);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'montant' => ['sometimes', 'integer', 'min:1'],
            'session_ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);

        $concours = $this->concours($company);

        DB::transaction(function () use ($concours, $data): void {
            $concours->update($data);

            // La date vaut pour toute la session : elle s'applique aussi aux accès
            // en cours. Ceux des sessions passées restent fermés.
            if ($concours->wasChanged('session_ends_on')) {
                Paiement::query()
                    ->grantingAccess()
                    ->where('target_type', PaymentTargetType::Concours)
                    ->where('target_id', $concours->id)
                    ->update(['access_until' => $concours->session_ends_on?->endOfDay()]);
            }
        });

        return $this->describe($company->refresh(), $request->user());
    }

    /**
     * Candidats inscrits au centre, avec l'état de leur accès à la préparation.
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(Request $request): array
    {
        $company = $this->company($request);
        Gate::authorize('manage', $company);

        $paiements = Paiement::query()
            ->grantingAccess()
            ->where('target_type', PaymentTargetType::Concours)
            ->where('target_id', $company->preparation_concours_id)
            ->oldest('validated_at')
            ->get()
            ->keyBy('user_id');

        return User::query()
            ->whereHas('inscriptions', fn ($query) => $query->where('company_id', $company->id)->where('is_active', true))
            ->latest()
            ->get()
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'full_name' => $user->full_name,
                'email' => $user->email,
                'phone' => $user->phone,
                'is_active' => $user->is_active,
                'created_at' => $user->created_at,
                'free_access' => $user->free_access,
                'has_access' => $user->free_access || $paiements->has($user->id),
                'access_until' => $paiements->get($user->id)?->access_until,
            ])->all();
    }

    private function company(Request $request): Company
    {
        $data = $request->validate(['company_id' => ['required', 'uuid']]);

        return Company::findOrFail($data['company_id']);
    }

    private function concours(Company $company): Concours
    {
        return $company->preparationConcours ?? abort(404, 'La préparation n’est pas encore configurée.');
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(Company $company, User $user): array
    {
        $concours = $this->concours($company);
        $paiement = $user->paiements()
            ->grantingAccess()
            ->where('target_type', PaymentTargetType::Concours)
            ->where('target_id', $concours->id)
            ->latest('validated_at')
            ->first();

        return [
            'concours_id' => $concours->id,
            'name' => $concours->name,
            'description' => $concours->description,
            'montant' => $concours->montant,
            'session_ends_on' => $concours->session_ends_on?->format('Y-m-d'),
            'session_closed' => $concours->isSessionClosed(),
            'has_access' => $user->isStaffOf($company->id) || $user->free_access || $paiement !== null,
            'free_access' => $user->free_access,
            'access_until' => $paiement?->access_until,
        ];
    }
}
