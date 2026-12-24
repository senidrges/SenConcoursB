<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sessions de paiement
    |--------------------------------------------------------------------------
    |
    | Durée de vie (en minutes) d'une session de paiement Mobile Money tant que
    | le candidat n'a pas soumis sa preuve. Au-delà, la session expire.
    |
    */

    'payment_session_ttl_minutes' => (int) env('PAYMENT_SESSION_TTL_MINUTES', 60),

    /*
    |--------------------------------------------------------------------------
    | Fichiers des sujets
    |--------------------------------------------------------------------------
    |
    | Les fichiers des sujets sont privés : l'API ne fournit qu'une URL signée
    | temporaire aux utilisateurs qui y ont accès.
    |
    */

    'sujet_file_url_ttl_minutes' => (int) env('SUJET_FILE_URL_TTL_MINUTES', 360),

    /*
    |--------------------------------------------------------------------------
    | Lien profond de l'application mobile
    |--------------------------------------------------------------------------
    |
    | Le lien de réinitialisation envoyé par email redirige vers ce schéma pour
    | ouvrir l'écran de choix du nouveau mot de passe dans l'application.
    |
    */

    'app_scheme' => env('MOBILE_APP_SCHEME', 'concours'),

];
