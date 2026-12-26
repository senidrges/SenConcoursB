<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;

/**
 * Réglages (ligne unique) des gestes secrets de l'écran de connexion. Les
 * phrases et le secret d'inscription ne sont stockés que hachés.
 */
#[Fillable([
    'company_gesture_mode', 'company_gesture_taps',
    'super_admin_gesture_mode', 'super_admin_gesture_taps',
    'company_gesture_phrase_hash', 'super_admin_gesture_phrase_hash',
    'super_admin_registration_secret_hash',
])]
class SecuritySetting extends Model
{
    public const PUBLIC_FIELDS = [
        'company_gesture_mode', 'company_gesture_taps',
        'super_admin_gesture_mode', 'super_admin_gesture_taps',
    ];

    public $incrementing = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_gesture_taps' => 'integer',
            'super_admin_gesture_taps' => 'integer',
        ];
    }

    public static function current(): self
    {
        return self::query()->findOrFail(1);
    }

    /**
     * Toujours faux tant qu'aucun secret n'est configuré.
     */
    public function matches(string $hashField, string $candidate): bool
    {
        $hash = $this->getAttribute($hashField);

        return $hash !== null && Hash::check(trim($candidate), $hash);
    }
}
