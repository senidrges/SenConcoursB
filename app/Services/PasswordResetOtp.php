<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\User;
use App\Notifications\PasswordResetCode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Code à 6 chiffres envoyé par email pour réinitialiser un mot de passe.
 *
 * Un email inconnu suit exactement le même parcours (sans envoi) : les réponses
 * ne révèlent pas si un compte existe.
 */
class PasswordResetOtp
{
    private const EXPIRES_IN = 600;

    private const RESEND_AFTER = 60;

    private const MAX_SENDS_PER_HOUR = 5;

    private const MAX_ATTEMPTS = 5;

    /**
     * Envoie un code. Si le précédent vient de partir, il reste valable et
     * aucun nouvel email n'est envoyé.
     *
     * @return array{resend_in: int, expires_in: int} délais en secondes
     */
    public function send(string $email): array
    {
        // `add` est atomique : deux demandes simultanées n'envoient qu'un code.
        if (! Cache::add($this->key('cooldown', $email), now()->getTimestamp() + self::RESEND_AFTER, self::RESEND_AFTER)) {
            return $this->delays($email);
        }

        if (RateLimiter::tooManyAttempts($this->key('sends', $email), self::MAX_SENDS_PER_HOUR)) {
            Cache::forget($this->key('cooldown', $email));
            $minutes = (int) ceil(RateLimiter::availableIn($this->key('sends', $email)) / 60);

            throw new BusinessRuleException("Trop de codes demandés. Réessayez dans {$minutes} min.", 429);
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $user = User::where('email', $email)->first();

        Cache::put($this->key('code', $email), [
            'hash' => Hash::make($code),
            'expires_at' => now()->getTimestamp() + self::EXPIRES_IN,
        ], self::EXPIRES_IN);
        RateLimiter::clear($this->key('attempts', $email));

        try {
            $user?->notify(new PasswordResetCode($code, intdiv(self::EXPIRES_IN, 60)));
        } catch (Throwable $exception) {
            report($exception);
            Cache::forget($this->key('code', $email));
            Cache::forget($this->key('cooldown', $email));

            throw new BusinessRuleException('L’email n’a pas pu être envoyé. Réessayez dans un instant.');
        }

        RateLimiter::hit($this->key('sends', $email), 3600);

        return $this->delays($email);
    }

    /**
     * Échange un code valide, utilisable une seule fois, contre le jeton
     * attendu par `auth/reset-password`.
     *
     * Statut 422 : code incorrect, un autre essai est possible.
     * Statut 410 : code inutilisable, il faut en demander un nouveau.
     */
    public function verify(string $email, string $code): string
    {
        $stored = Cache::get($this->key('code', $email));

        if ($stored === null || $stored['expires_at'] <= now()->getTimestamp()) {
            throw new BusinessRuleException('Ce code a expiré. Demandez-en un nouveau.', 410);
        }

        // Compté avant la comparaison, pour borner aussi les essais simultanés.
        $attempts = RateLimiter::hit($this->key('attempts', $email), self::EXPIRES_IN);

        if ($attempts <= self::MAX_ATTEMPTS && Hash::check($code, $stored['hash'])) {
            $user = User::where('email', $email)->first();

            // `pull` : un même code ne peut pas donner deux jetons.
            if ($user !== null && Cache::pull($this->key('code', $email)) !== null) {
                // S'il recommence aussitôt, l'utilisateur doit recevoir un nouveau code.
                Cache::forget($this->key('cooldown', $email));

                return Password::createToken($user);
            }
        }

        if ($attempts >= self::MAX_ATTEMPTS) {
            // Un nouveau code peut être demandé sans attendre.
            Cache::forget($this->key('code', $email));
            Cache::forget($this->key('cooldown', $email));

            throw new BusinessRuleException('Trop d’essais incorrects. Demandez un nouveau code.', 410);
        }

        $left = self::MAX_ATTEMPTS - $attempts;

        throw new BusinessRuleException('Code incorrect. Il vous reste '.$left.($left > 1 ? ' essais.' : ' essai.'));
    }

    /**
     * @return array{resend_in: int, expires_in: int}
     */
    private function delays(string $email): array
    {
        $now = now()->getTimestamp();

        return [
            'resend_in' => max(0, (int) Cache::get($this->key('cooldown', $email), $now) - $now),
            'expires_in' => max(0, (Cache::get($this->key('code', $email))['expires_at'] ?? $now) - $now),
        ];
    }

    private function key(string $name, string $email): string
    {
        return "password-otp:{$name}:".sha1($email);
    }
}
