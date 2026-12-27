<?php

namespace App\Providers;

use Anthropic\Client;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Client::class, fn (): Client => new Client(apiKey: config('services.anthropic.key')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        JsonResource::withoutWrapping();

        ResetPassword::createUrlUsing(fn ($user, string $token): string => route('password.reset', [
            'token' => $token,
            'email' => $user->email,
        ]));

        ResetPassword::toMailUsing(fn ($user, string $token): MailMessage => (new MailMessage)
            ->subject('Choisissez votre mot de passe')
            ->greeting("Bonjour {$user->full_name},")
            ->line('Ouvrez ce lien depuis votre téléphone pour choisir un nouveau mot de passe dans l’application.')
            ->action('Choisir mon mot de passe', route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->line(sprintf('Ce lien expire dans %d minutes.', config('auth.passwords.users.expire')))
            ->line('Si vous n’êtes pas à l’origine de cette demande, ignorez cet email.')
            ->salutation('L’équipe '.config('app.name')));

        foreach (['auth', 'password-otp'] as $name) {
            RateLimiter::for($name, fn (Request $request): Limit => Limit::perMinute(10)->by(
                Str::lower($request->string('email')).'|'.$request->ip()
            ));
        }

        RateLimiter::for('sensitive', fn (Request $request): Limit => Limit::perMinute(5)->by($request->ip()));

        RateLimiter::for('ocr', fn (Request $request): Limit => Limit::perMinute(10)->by($request->user()?->id ?: $request->ip()));
    }
}
