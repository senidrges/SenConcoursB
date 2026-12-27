<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentNetwork;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\PaymentTargetType;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaiementResource;
use App\Models\Company;
use App\Models\Paiement;
use App\Services\Payments\ManualMobileMoney;
use App\Services\Payments\SebpayCheckout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PaiementController extends Controller
{
    public function __construct(private ManualMobileMoney $payments, private SebpayCheckout $sebpay) {}

    /**
     * Paiements d'une entreprise (administrateurs) ou de toute la plateforme
     * (super admin, sans `company_id`).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'company_id' => ['nullable', 'uuid'],
            'user_id' => ['nullable', 'uuid'],
            'statut' => ['nullable', Rule::enum(PaymentStatus::class)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:100'],
            'deletion' => ['nullable', 'in:active,deleted,all'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        if (isset($data['company_id'])) {
            Gate::authorize('manage', Company::findOrFail($data['company_id']));
        } else {
            abort_unless($request->user()->isSuperAdmin(), 403);
        }

        $deletion = $data['deletion'] ?? (isset($data['company_id']) ? 'all' : 'active');

        $paiements = Paiement::query()
            ->with(['user', 'company'])
            ->when($data['company_id'] ?? null, fn (Builder $query, string $id) => $query->where('company_id', $id))
            ->when($data['user_id'] ?? null, fn (Builder $query, string $id) => $query->where('user_id', $id))
            ->when($data['statut'] ?? null, fn (Builder $query, string $statut) => $query->where('statut', $statut))
            ->when($data['date_from'] ?? null, fn (Builder $query, string $date) => $query->where('created_at', '>=', $date))
            ->when($data['date_to'] ?? null, fn (Builder $query, string $date) => $query->where('created_at', '<=', $date))
            ->when($data['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->where('numero_transaction', 'like', "%{$search}%")
                ->orWhere('phone_number', 'like', "%{$search}%")))
            ->when($deletion !== 'all', fn (Builder $query) => $query->where('deleted_by_user', $deletion === 'deleted'))
            ->latest()
            ->when($data['limit'] ?? null, fn (Builder $query, int $limit) => $query->limit($limit))
            ->get();

        Paiement::attachTargetNames($paiements);

        return PaiementResource::collection($paiements);
    }

    /**
     * Paiements du candidat connecté, hors paiements qu'il a masqués.
     */
    public function mine(Request $request): AnonymousResourceCollection
    {
        $paiements = $request->user()->paiements()
            ->where('deleted_by_user', false)
            ->latest()
            ->get();

        Paiement::attachTargetNames($paiements);

        return PaiementResource::collection($paiements);
    }

    /**
     * Dernier paiement du candidat pour une cible donnée.
     */
    public function forTarget(Request $request): JsonResponse
    {
        $data = $request->validate([
            'target_type' => ['required', Rule::enum(PaymentTargetType::class)],
            'target_id' => ['required', 'uuid'],
        ]);

        $paiement = $request->user()->paiements()
            ->where('target_type', $data['target_type'])
            ->where('target_id', $data['target_id'])
            ->where('deleted_by_user', false)
            ->latest()
            ->first();

        return response()->json($paiement ? PaiementResource::make($paiement) : null);
    }

    public function show(Paiement $paiement): PaiementResource
    {
        Gate::authorize('view', $paiement);

        $paiement->load(['user', 'company']);
        Paiement::attachTargetNames([$paiement]);

        return PaiementResource::make($paiement);
    }

    /**
     * Ouvre une session de paiement. Le montant est calculé par le serveur.
     */
    public function initiate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => ['required', 'uuid'],
            'target_type' => ['required', Rule::enum(PaymentTargetType::class)],
            'target_id' => ['required', 'uuid'],
            'provider' => ['sometimes', Rule::enum(PaymentProvider::class)->only([PaymentProvider::ManualMomo, PaymentProvider::Sebpay])],
            'network' => ['required_unless:provider,sebpay', Rule::enum(PaymentNetwork::class)],
            'phone_number' => ['required_unless:provider,sebpay', 'string', 'max:32'],
        ]);

        Gate::authorize('viewContent', Company::findOrFail($data['company_id']));

        if (($data['provider'] ?? null) === PaymentProvider::Sebpay->value) {
            $paiement = $this->sebpay->initiate($request->user(), $data);

            return response()->json([
                'paiement' => PaiementResource::make($paiement),
                'instructions' => [
                    'mode' => 'redirect',
                    'message' => 'Vous allez payer sur la page sécurisée de SebPay. Votre accès s’ouvre dès que le paiement est confirmé.',
                    'paymentUrl' => $paiement->checkout_url,
                ],
            ], 201);
        }

        $session = $this->payments->initiate($request->user(), $data);

        return response()->json([
            'paiement' => PaiementResource::make($session['paiement']),
            'instructions' => [
                'mode' => 'manual',
                'message' => $session['message'],
                'mobileMoneyNumbers' => $session['mobile_money_numbers']->map(fn ($number) => [
                    'network' => $number->network,
                    'phoneNumber' => $number->phone_number,
                    'accountName' => $number->account_name,
                    'ussdCode' => $number->ussd_code,
                ])->values(),
            ],
        ], 201);
    }

    public function submitProof(Request $request, Paiement $paiement): PaiementResource
    {
        Gate::authorize('act', $paiement);

        $data = $request->validate([
            'numero_transaction' => ['required', 'string', 'max:100'],
            'phone_number' => ['required', 'string', 'max:32'],
            'montant_paye' => ['required', 'integer', 'min:0'],
        ]);

        return PaiementResource::make($this->payments->submitProof(
            $paiement,
            $data['numero_transaction'],
            $data['phone_number'],
            $data['montant_paye'],
        ));
    }

    public function cancel(Paiement $paiement): PaiementResource
    {
        Gate::authorize('act', $paiement);

        return PaiementResource::make($this->isSebpay($paiement)
            ? $this->sebpay->cancel($paiement)
            : $this->payments->cancel($paiement));
    }

    /**
     * Relit l'état d'un paiement automatique auprès du prestataire.
     */
    public function sync(Paiement $paiement): PaiementResource
    {
        Gate::authorize('view', $paiement);

        return PaiementResource::make($this->isSebpay($paiement) ? $this->sebpay->sync($paiement) : $paiement);
    }

    public function hide(Paiement $paiement): JsonResponse
    {
        Gate::authorize('act', $paiement);

        $this->payments->hideForCandidate($paiement);

        return response()->json(null, 204);
    }

    public function validatePayment(Request $request, Paiement $paiement): PaiementResource
    {
        Gate::authorize('review', $paiement);

        return PaiementResource::make($this->payments->validate($paiement, $request->user()));
    }

    public function reject(Request $request, Paiement $paiement): PaiementResource
    {
        Gate::authorize('review', $paiement);

        $data = $request->validate(['motif_rejet' => ['required', 'string', 'max:1000']]);

        return PaiementResource::make($this->payments->reject($paiement, $request->user(), $data['motif_rejet']));
    }

    /**
     * Suppression définitive (super admin). Un paiement validé est protégé.
     */
    public function destroy(Paiement $paiement): JsonResponse
    {
        Gate::authorize('delete', $paiement);

        $paiement->delete();

        return response()->json(null, 204);
    }

    /**
     * @return array{name: string}
     */
    public function targetName(Request $request): array
    {
        $data = $request->validate([
            'target_type' => ['required', Rule::enum(PaymentTargetType::class)],
            'target_id' => ['required', 'uuid'],
        ]);

        $paiement = new Paiement(['target_type' => $data['target_type'], 'target_id' => $data['target_id']]);

        return ['name' => $paiement->targetName()];
    }

    private function isSebpay(Paiement $paiement): bool
    {
        return $paiement->provider === PaymentProvider::Sebpay->value;
    }
}
