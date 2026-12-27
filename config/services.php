<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'ocr_model' => env('ANTHROPIC_OCR_MODEL', 'claude-haiku-5-5'),
    ],

    'expo' => [
        'push_url' => env('EXPO_PUSH_URL', 'https://exp.host/--/api/v2/push/send'),
        'access_token' => env('EXPO_ACCESS_TOKEN'),
    ],

    // Les clés sont propres à chaque centre et saisies par le super admin.
    'sebpay' => [
        'enabled' => (bool) env('SEBPAY_ENABLED', false),
        'live_url' => env('SEBPAY_LIVE_URL', 'https://newapi.sebpay.bj/api/v1'),
        // La documentation indique api.sandbox.sebpay.bj, qui n'existe pas (27/12/2026).
        'sandbox_url' => env('SEBPAY_SANDBOX_URL', 'https://api.sandbox.sebpay.africa/api/v1'),
        // Avec des clés de test, un faux paiement ouvre un vrai accès.
        'allow_sandbox' => (bool) env('SEBPAY_ALLOW_SANDBOX', env('APP_ENV') !== 'production'),
    ],

];
