<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Company;
use App\Models\User;
use App\Services\MediaStorage;
use App\Services\PasswordResetOtp;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private MediaStorage $storage) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:32'],
            'password' => ['required', 'string', PasswordRule::min(6)],
            'role' => ['sometimes', Rule::in([UserRole::Candidat->value, UserRole::User->value])],
            'avatar' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'device_name' => ['sometimes', 'string', 'max:100'],
        ]);

        $user = User::create([
            'full_name' => $data['full_name'],
            'email' => mb_strtolower($data['email']),
            'phone' => $data['phone'],
            'password' => $data['password'],
            'role' => $data['role'] ?? UserRole::Candidat->value,
            'avatar_path' => $request->hasFile('avatar')
                ? $this->storage->storePublic($request->file('avatar'), 'user-avatars')
                : null,
        ]);

        $this->joinOnlyCentre($user);

        return $this->tokenResponse($user, $data['device_name'] ?? 'mobile', 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['sometimes', 'string', 'max:100'],
        ]);

        $user = User::where('email', mb_strtolower($data['email']))->first();

        if ($user === null || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'Email ou mot de passe incorrect.']);
        }

        if (! $user->is_active) {
            throw new BusinessRuleException('Votre compte est désactivé.', 403);
        }

        return $this->tokenResponse($user, $data['device_name'] ?? 'mobile');
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(null, 204);
    }

    public function me(Request $request): UserResource
    {
        $user = $request->user();

        if (! $user->is_active) {
            throw new BusinessRuleException('Votre compte est désactivé.', 403);
        }

        return UserResource::make($user);
    }

    public function updateMe(Request $request): UserResource
    {
        $user = $request->user();

        $data = $request->validate([
            'full_name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'string', 'max:32'],
            'avatar' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'pin_hash' => ['sometimes', 'nullable', 'string', 'size:64'],
            'biometric_enabled' => ['sometimes', 'boolean'],
        ]);

        if ($request->hasFile('avatar')) {
            $data['avatar_path'] = $this->storage->replacePublic($user->avatar_path, $request->file('avatar'), 'user-avatars');
        }

        unset($data['avatar']);
        $user->update($data);

        return UserResource::make($user);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', PasswordRule::min(8)],
        ]);

        $request->user()->update(['password' => $data['password']]);

        return response()->json(null, 204);
    }

    /**
     * « Mot de passe oublié » : envoie (ou renvoie) un code par email.
     */
    public function sendPasswordOtp(Request $request, PasswordResetOtp $otp): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        return response()->json($otp->send(mb_strtolower($data['email'])));
    }

    /**
     * Vérifie le code reçu et renvoie le jeton à transmettre à `reset-password`.
     */
    public function verifyPasswordOtp(Request $request, PasswordResetOtp $otp): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string', 'digits:6'],
        ]);

        return response()->json(['token' => $otp->verify(mb_strtolower($data['email']), $data['code'])]);
    }

    /**
     * Envoi d'un lien : conservé pour les versions de l'application sans code.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        Password::sendResetLink(['email' => mb_strtolower($data['email'])]);

        return response()->json([
            'message' => 'Si un compte existe pour cet email, un lien de réinitialisation vient d’être envoyé.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', PasswordRule::min(8)],
        ]);

        $status = Password::reset(
            ['email' => mb_strtolower($data['email']), 'token' => $data['token'], 'password' => $data['password']],
            function (User $user, string $password): void {
                $user->forceFill(['password' => $password])->save();
                $user->tokens()->delete();

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw new BusinessRuleException('Votre demande a expiré. Recommencez depuis « Mot de passe oublié ».');
        }

        return response()->json(null, 204);
    }

    /**
     * Lien cliquable des emails : ouvre l'application sur l'écran de reset.
     */
    public function redirectToApp(Request $request, string $token): RedirectResponse
    {
        $query = http_build_query(['token' => $token, 'email' => $request->query('email')]);

        return redirect()->away(config('concours.app_scheme').'://reset-password?'.$query);
    }

    /**
     * Inscrit le candidat au centre dont la préparation est activée, s'il est unique.
     */
    private function joinOnlyCentre(User $user): void
    {
        $centres = Company::query()->openToCandidates()->whereNotNull('preparation_concours_id')->limit(2)->pluck('id');

        if ($user->role === UserRole::Candidat && $centres->count() === 1) {
            $user->inscriptions()->create(['company_id' => $centres->first(), 'is_active' => true]);
        }
    }

    private function tokenResponse(User $user, string $deviceName, int $status = 200): JsonResponse
    {
        // La réponse décrit l'utilisateur lui-même : elle inclut son pin_hash.
        Auth::setUser($user);

        return response()->json([
            'token' => $user->createToken($deviceName)->plainTextToken,
            'user' => UserResource::make($user->refresh()),
        ], $status);
    }
}
