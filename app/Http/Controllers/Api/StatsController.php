<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\CompanySummaryResource;
use App\Models\CandidateInscription;
use App\Models\Company;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Statistiques de la plateforme, réservées au super admin.
 */
class StatsController extends Controller
{
    /**
     * @return array<string, int>
     */
    public function platform(Request $request): array
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $paiements = $this->paiementsInPeriod($request);

        return [
            'totalCompanies' => Company::count(),
            'activeCompanies' => Company::where('is_active', true)->count(),
            'totalUsers' => User::count(),
            'candidates' => User::where('role', UserRole::Candidat)->count(),
            'totalPaiements' => (clone $paiements)->count(),
            'validatedPaiements' => (clone $paiements)->where('statut', PaymentStatus::Valide)->count(),
            'pendingPaiements' => (clone $paiements)->where('statut', PaymentStatus::EnAttente)->count(),
            'totalRevenue' => (int) (clone $paiements)->where('statut', PaymentStatus::Valide)->sum('montant_paye'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function perCompany(Request $request): array
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $staffCounts = User::query()
            ->whereNotNull('company_id')
            ->selectRaw('company_id, COUNT(*) AS aggregate')
            ->groupBy('company_id')
            ->pluck('aggregate', 'company_id');

        $candidateCounts = CandidateInscription::query()
            ->where('is_active', true)
            ->selectRaw('company_id, COUNT(*) AS aggregate')
            ->groupBy('company_id')
            ->pluck('aggregate', 'company_id');

        $paiementCounts = $this->paiementsInPeriod($request)
            ->selectRaw('company_id, COUNT(*) AS paiements_count')
            ->selectRaw('SUM(CASE WHEN statut = ? THEN 1 ELSE 0 END) AS validated_count', [PaymentStatus::Valide->value])
            ->selectRaw('SUM(CASE WHEN statut = ? THEN montant_paye ELSE 0 END) AS revenue', [PaymentStatus::Valide->value])
            ->groupBy('company_id')
            ->get()
            ->keyBy('company_id');

        return Company::query()->orderBy('name')->get()->map(fn (Company $company): array => [
            'company' => CompanySummaryResource::make($company),
            'usersCount' => (int) ($staffCounts[$company->id] ?? 0) + (int) ($candidateCounts[$company->id] ?? 0),
            'candidatesCount' => (int) ($candidateCounts[$company->id] ?? 0),
            'paiementsCount' => (int) ($paiementCounts[$company->id]->paiements_count ?? 0),
            'validatedCount' => (int) ($paiementCounts[$company->id]->validated_count ?? 0),
            'revenue' => (int) ($paiementCounts[$company->id]->revenue ?? 0),
        ])->all();
    }

    /**
     * @return Builder<Paiement>
     */
    private function paiementsInPeriod(Request $request): Builder
    {
        $data = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return Paiement::query()
            ->when($data['date_from'] ?? null, fn (Builder $query, string $date) => $query->where('created_at', '>=', $date))
            ->when($data['date_to'] ?? null, fn (Builder $query, string $date) => $query->where('created_at', '<=', $date));
    }
}
