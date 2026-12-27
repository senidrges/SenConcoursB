<?php

namespace App\Http\Controllers\Api;

use App\Enums\CompanyValidationStatus;
use App\Enums\NotificationType;
use App\Enums\PaymentProvider;
use App\Enums\UserRole;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\CompanyResource;
use App\Models\Company;
use App\Models\Concours;
use App\Models\Matiere;
use App\Models\User;
use App\Services\MediaStorage;
use App\Services\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;

class CompanyController extends Controller
{
    public function __construct(private MediaStorage $storage, private Notifier $notifier) {}

    /**
     * Le super admin voit toutes les entreprises ; les autres seulement les
     * entreprises actives (recherche d'inscription des candidats).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'validation_status' => ['nullable', Rule::enum(CompanyValidationStatus::class)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'offset' => ['nullable', 'integer', 'min:0'],
            'order' => ['nullable', 'in:name,recent'],
        ]);

        $query = Company::query();

        if (! $request->user()->isSuperAdmin()) {
            $query->openToCandidates();
        } elseif ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $query->when($data['validation_status'] ?? null, fn ($query, string $status) => $query->where('validation_status', $status));

        if ($search = $data['search'] ?? null) {
            $query->where(fn ($query) => $query
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('responsible_name', 'like', "%{$search}%"));
        }

        ($data['order'] ?? 'recent') === 'name' ? $query->orderBy('name') : $query->latest();

        if (isset($data['limit'])) {
            $query->offset($data['offset'] ?? 0)->limit($data['limit']);
        }

        return CompanyResource::collection($query->get());
    }

    public function show(Company $company): CompanyResource
    {
        Gate::authorize('view', $company);

        return CompanyResource::make($company);
    }

    /**
     * Crée l'entreprise et son super admin entreprise, qui reçoit un lien pour
     * définir son mot de passe.
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', Company::class);

        // Ancien format : l'email et le responsable de l'entreprise servent d'administrateur.
        if (! $request->has('admin')) {
            $request->merge(['admin' => [
                'full_name' => $request->input('responsible_name'),
                'email' => $request->input('email'),
                'phone' => $request->input('responsible_phone'),
            ]]);
        }

        $data = $request->validate([
            ...$this->creationRules(),
            'logo' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'admin_avatar' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $company = $this->createWithAdministrator($data, Str::password(32), [
            'created_via' => 'admin',
            'validation_status' => CompanyValidationStatus::Validated,
            'validated_at' => now(),
            'validated_by' => $request->user()->id,
            'logo_path' => $request->hasFile('logo')
                ? $this->storage->storePublic($request->file('logo'), 'company-logos')
                : null,
        ], $request->hasFile('admin_avatar')
            ? $this->storage->storePublic($request->file('admin_avatar'), 'user-avatars')
            : null);

        Password::sendResetLink(['email' => mb_strtolower($data['admin']['email'])]);

        return CompanyResource::make($company)->response()->setStatusCode(201);
    }

    /**
     * Création publique en libre-service : le créateur devient administrateur
     * et choisit son mot de passe. Le centre reste invisible des candidats
     * jusqu'à sa validation par le super admin.
     */
    public function selfStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...$this->creationRules(),
            'admin.password' => ['required', 'string', PasswordRule::min(6)],
        ]);

        $company = $this->createWithAdministrator($data, $data['admin']['password'], [
            'created_via' => 'self_service',
            'validation_status' => CompanyValidationStatus::Pending,
        ]);

        $this->notifier->send(
            User::query()->where('role', UserRole::SuperAdmin)->where('is_active', true)->pluck('id'),
            NotificationType::CompanyPendingValidation,
            'Nouveau centre en attente de validation',
            sprintf('Le centre « %s » a été créé en libre-service et attend votre validation.', $company->name ?? 'Sans nom'),
            ['companyId' => $company->id],
        );

        // Le créateur n'est pas connecté : on lui communique son code ici.
        return response()->json([
            ...CompanyResource::make($company)->resolve($request),
            'join_code' => $company->join_code,
        ], 201);
    }

    public function validateCompany(Request $request, Company $company): CompanyResource
    {
        return $this->review($request, $company, CompanyValidationStatus::Validated);
    }

    public function rejectCompany(Request $request, Company $company): CompanyResource
    {
        return $this->review($request, $company, CompanyValidationStatus::Rejected);
    }

    public function update(Request $request, Company $company): CompanyResource
    {
        Gate::authorize('update', $company);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255'],
            'responsible_name' => ['sometimes', 'string', 'max:255'],
            'responsible_phone' => ['sometimes', 'string', 'max:32'],
            'policy_accepted' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'enabled_payment_providers' => ['sometimes', 'array'],
            'enabled_payment_providers.*' => [Rule::enum(PaymentProvider::class)->only(PaymentProvider::available())],
            'logo' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'enabled_payment_providers.*' => 'Ce mode de paiement n’est pas encore disponible.',
        ]);

        if (in_array(PaymentProvider::Sebpay->value, $data['enabled_payment_providers'] ?? [], true)
            && ! $company->sebpayCredentials()->exists()) {
            throw new BusinessRuleException('Enregistrez d’abord les clés SebPay de ce centre.');
        }

        if ($request->hasFile('logo')) {
            $data['logo_path'] = $this->storage->replacePublic($company->logo_path, $request->file('logo'), 'company-logos');
        }

        unset($data['logo']);
        $company->update($data);

        return CompanyResource::make($company);
    }

    public function destroy(Company $company): JsonResponse
    {
        Gate::authorize('delete', $company);

        DB::transaction(function () use ($company): void {
            $company->update(['preparation_concours_id' => null]);
            Matiere::query()->where('company_id', $company->id)->delete();
            Concours::query()->where('company_id', $company->id)->delete();
            $company->delete();
        });

        $this->storage->deletePublic($company->logo_path);

        return response()->json(null, 204);
    }

    public function toggleActive(Request $request): JsonResponse
    {
        Gate::authorize('create', Company::class);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['uuid'],
            'is_active' => ['required', 'boolean'],
        ]);

        Company::query()->whereIn('id', $data['ids'])->update(['is_active' => $data['is_active']]);

        return response()->json(null, 204);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function creationRules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'admin' => ['required', 'array'],
            'admin.full_name' => ['nullable', 'string', 'max:255'],
            'admin.email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'admin.phone' => ['required', 'string', 'max:32'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $attributes
     */
    private function createWithAdministrator(array $data, string $password, array $attributes, ?string $avatarPath = null): Company
    {
        $admin = $data['admin'];
        $adminName = $admin['full_name'] ?? $data['name'] ?? 'Administrateur';

        return DB::transaction(function () use ($data, $admin, $adminName, $password, $attributes, $avatarPath): Company {
            $company = Company::create([
                'name' => $data['name'] ?? null,
                'email' => isset($data['email']) ? mb_strtolower($data['email']) : null,
                'phone' => $data['phone'] ?? null,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'responsible_name' => $adminName,
                'responsible_phone' => $admin['phone'],
                'policy_accepted' => true,
                'is_active' => true,
                ...$attributes,
            ]);

            User::create([
                'company_id' => $company->id,
                'full_name' => $adminName,
                'email' => mb_strtolower($admin['email']),
                'phone' => $admin['phone'],
                'password' => $password,
                'role' => UserRole::SuperAdminEntreprise,
                'avatar_path' => $avatarPath,
            ]);

            return $company;
        });
    }

    private function review(Request $request, Company $company, CompanyValidationStatus $status): CompanyResource
    {
        Gate::authorize('update', $company);

        $wasPending = $company->validation_status === CompanyValidationStatus::Pending;

        $company->update([
            'validation_status' => $status,
            'validated_at' => now(),
            'validated_by' => $request->user()->id,
        ]);

        if ($wasPending) {
            $isValidated = $status === CompanyValidationStatus::Validated;
            $name = $company->name ?? 'Sans nom';

            $this->notifier->send(
                $company->users()->whereIn('role', UserRole::managers())->where('is_active', true)->pluck('id'),
                $isValidated ? NotificationType::CompanyValidated : NotificationType::CompanyRejected,
                $isValidated ? 'Centre validé' : 'Centre rejeté',
                $isValidated
                    ? "Votre centre « {$name} » a été validé. Les candidats peuvent désormais le rejoindre et payer."
                    : "Votre centre « {$name} » n’a pas été validé.",
                ['companyId' => $company->id],
            );
        }

        return CompanyResource::make($company);
    }
}
