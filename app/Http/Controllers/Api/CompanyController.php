<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\CompanyResource;
use App\Models\Company;
use App\Models\Concours;
use App\Models\Matiere;
use App\Models\User;
use App\Services\MediaStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class CompanyController extends Controller
{
    public function __construct(private MediaStorage $storage) {}

    /**
     * Le super admin voit toutes les entreprises ; les autres seulement les
     * entreprises actives (recherche d'inscription des candidats).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'offset' => ['nullable', 'integer', 'min:0'],
            'order' => ['nullable', 'in:name,recent'],
        ]);

        $query = Company::query();

        if (! $request->user()->isSuperAdmin()) {
            $query->where('is_active', true);
        } elseif ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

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

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'responsible_name' => ['required', 'string', 'max:255'],
            'responsible_phone' => ['required', 'string', 'max:32'],
            'policy_accepted' => ['required', 'accepted'],
            'logo' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $company = DB::transaction(function () use ($data, $request): Company {
            $company = Company::create([
                ...$data,
                'email' => mb_strtolower($data['email']),
                'policy_accepted' => true,
                'logo_path' => $request->hasFile('logo')
                    ? $this->storage->storePublic($request->file('logo'), 'company-logos')
                    : null,
            ]);

            User::create([
                'company_id' => $company->id,
                'full_name' => $data['responsible_name'],
                'email' => $company->email,
                'phone' => $data['responsible_phone'],
                'password' => Str::password(32),
                'role' => UserRole::SuperAdminEntreprise,
            ]);

            return $company;
        });

        Password::sendResetLink(['email' => $company->email]);

        return CompanyResource::make($company)->response()->setStatusCode(201);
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
            'logo' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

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
}
