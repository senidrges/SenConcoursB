<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\SecuritySetting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Gestes secrets de l'écran de connexion et inscription d'un super admin.
 */
class SecuritySettingController extends Controller
{
    /**
     * Public : modes et seuils uniquement, jamais les secrets.
     *
     * @return array<string, mixed>
     */
    public function show(): array
    {
        return SecuritySetting::current()->only(SecuritySetting::PUBLIC_FIELDS);
    }

    /**
     * @return array{valid: bool}
     */
    public function verify(Request $request): array
    {
        $data = $request->validate([
            'gesture' => ['required', Rule::in(['company', 'super_admin'])],
            'phrase' => ['required', 'string', 'max:255'],
        ]);

        return ['valid' => SecuritySetting::current()->matches("{$data['gesture']}_gesture_phrase_hash", $data['phrase'])];
    }

    /**
     * Un secret absent ou vide conserve la valeur existante.
     *
     * @return array<string, mixed>
     */
    public function update(Request $request): array
    {
        abort_unless($request->user()->isSuperAdmin(), 403);

        $data = $request->validate([
            'company_gesture_mode' => ['sometimes', Rule::in(['taps', 'phrase'])],
            'company_gesture_taps' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'super_admin_gesture_mode' => ['sometimes', Rule::in(['taps', 'phrase'])],
            'super_admin_gesture_taps' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'company_gesture_phrase' => ['sometimes', 'nullable', 'string', 'max:255'],
            'super_admin_gesture_phrase' => ['sometimes', 'nullable', 'string', 'max:255'],
            'super_admin_registration_secret' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        foreach (['company_gesture_phrase', 'super_admin_gesture_phrase', 'super_admin_registration_secret'] as $field) {
            if (filled($data[$field] ?? null)) {
                $data["{$field}_hash"] = Hash::make(trim($data[$field]));
            }

            unset($data[$field]);
        }

        $settings = SecuritySetting::current();
        $settings->update($data);

        return $settings->only(SecuritySetting::PUBLIC_FIELDS);
    }

    /**
     * Inscription d'un super admin, refusée sans le secret configuré par un
     * super admin existant.
     */
    public function registerSuperAdmin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'full_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:32'],
            'password' => ['required', 'string', PasswordRule::min(6)],
            'secret' => ['required', 'string', 'max:255'],
        ]);

        // Vérifié avant l'unicité de l'email, pour ne pas révéler les comptes existants.
        if (! SecuritySetting::current()->matches('super_admin_registration_secret_hash', $data['secret'])) {
            throw new BusinessRuleException('Phrase secrète invalide ou inscription désactivée.', 403);
        }

        $request->validate(['email' => ['unique:users,email']]);

        User::create([
            'full_name' => $data['full_name'] ?? 'Concepteur',
            'email' => mb_strtolower($data['email']),
            'phone' => $data['phone'],
            'password' => $data['password'],
            'role' => UserRole::SuperAdmin,
        ]);

        return response()->json(null, 201);
    }
}
