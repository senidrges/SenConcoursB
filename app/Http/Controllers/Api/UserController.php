<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Company;
use App\Models\User;
use App\Services\MediaStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Personnel des entreprises, et vue globale des comptes pour le super admin.
 */
class UserController extends Controller
{
    public function __construct(private MediaStorage $storage) {}

    /**
     * Avec `company_id` : personnel de l'entreprise (administrateurs).
     * Sans : tous les comptes de la plateforme (super admin).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'company_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(UserRole::class)],
            'is_active' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        if (isset($data['company_id'])) {
            Gate::authorize('manage', Company::findOrFail($data['company_id']));
        } else {
            abort_unless($request->user()->isSuperAdmin(), 403);
        }

        $users = User::query()
            ->with('company')
            ->when($data['company_id'] ?? null, fn (Builder $query, string $id) => $query->where('company_id', $id))
            ->when($data['role'] ?? null, fn (Builder $query, string $role) => $query->where('role', $role))
            ->when($request->has('is_active'), fn (Builder $query) => $query->where('is_active', $request->boolean('is_active')))
            ->when($data['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->where('full_name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")))
            ->latest()
            ->when($data['limit'] ?? null, fn (Builder $query, int $limit) => $query->limit($limit))
            ->get();

        return UserResource::collection($users);
    }

    public function store(Request $request): JsonResponse
    {
        $assignableRoles = $request->user()->isSuperAdmin() ? UserRole::staff() : UserRole::assignableByCompany();

        $data = $request->validate([
            'company_id' => ['required', 'uuid', 'exists:companies,id'],
            'full_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:32'],
            'password' => ['required', 'string', PasswordRule::min(8)],
            'role' => ['required', Rule::enum(UserRole::class)->only($assignableRoles)],
            'avatar' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        Gate::authorize('manage', Company::findOrFail($data['company_id']));

        $user = User::create([
            ...$data,
            'email' => mb_strtolower($data['email']),
            'avatar_path' => $request->hasFile('avatar')
                ? $this->storage->storePublic($request->file('avatar'), 'user-avatars')
                : null,
        ]);

        return UserResource::make($user->load('company'))->response()->setStatusCode(201);
    }

    public function show(User $user): UserResource
    {
        Gate::authorize('view', $user);

        return UserResource::make($user->load('company'));
    }

    public function update(Request $request, User $user): UserResource
    {
        Gate::authorize('update', $user);

        // L'application renvoie toujours le rôle : celui du responsable passe s'il est inchangé.
        $assignableRoles = match (true) {
            $request->user()->isSuperAdmin() => UserRole::cases(),
            $user->role === UserRole::SuperAdminEntreprise => [UserRole::SuperAdminEntreprise],
            default => UserRole::assignableByCompany(),
        };

        $data = $request->validate([
            'full_name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['sometimes', 'string', 'max:32'],
            'role' => ['sometimes', Rule::enum(UserRole::class)->only($assignableRoles)],
            'is_active' => ['sometimes', 'boolean'],
            'avatar' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        if ($request->hasFile('avatar')) {
            $data['avatar_path'] = $this->storage->replacePublic($user->avatar_path, $request->file('avatar'), 'user-avatars');
        }

        unset($data['avatar']);
        $user->update($data);

        if ($user->wasChanged('is_active') && ! $user->is_active) {
            $user->tokens()->delete();
        }

        return UserResource::make($user->load('company'));
    }

    public function destroy(User $user): JsonResponse
    {
        Gate::authorize('delete', $user);

        $this->storage->deletePublic($user->avatar_path);
        $user->delete();

        return response()->json(null, 204);
    }

    public function toggleActive(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['uuid'],
            'is_active' => ['required', 'boolean'],
        ]);

        $users = User::query()->whereIn('id', $data['ids'])->get();
        $users->each(fn (User $user) => Gate::authorize('update', $user));

        User::query()->whereIn('id', $users->modelKeys())->update(['is_active' => $data['is_active']]);

        if (! $data['is_active']) {
            $users->each(fn (User $user) => $user->tokens()->delete());
        }

        return response()->json(null, 204);
    }

    /**
     * Envoie un lien de réinitialisation du mot de passe à l'utilisateur.
     */
    public function sendPasswordReset(User $user): JsonResponse
    {
        Gate::authorize('update', $user);

        Password::sendResetLink(['email' => $user->email]);

        return response()->json(null, 204);
    }
}
