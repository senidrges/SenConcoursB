<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * Code à usage unique du parcours « Mot de passe oublié ».
 *
 * Envoyé sans file d'attente : l'utilisateur attend le code devant son écran.
 */
class PasswordResetCode extends Notification
{
    public function __construct(public readonly string $code, private readonly int $expiresInMinutes) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Votre code de réinitialisation')
            ->greeting("Bonjour {$notifiable->full_name},")
            ->line('Voici le code à saisir dans l’application pour choisir un nouveau mot de passe :')
            ->line(new HtmlString(
                '<strong style="display:block;text-align:center;font-size:32px;letter-spacing:8px;color:#1565C0;">'.$this->code.'</strong>'
            ))
            ->line("Ce code expire dans {$this->expiresInMinutes} minutes et ne sert qu’une fois. Si vous en demandez un autre, seul le dernier reçu fonctionne.")
            ->line('Ne le communiquez à personne. Si vous n’êtes pas à l’origine de cette demande, ignorez cet email.')
            ->salutation('L’équipe '.config('app.name'));
    }
}
