<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;

/**
 * Dernière version de l'application mobile, réglée dans le .env.
 */
class AppVersionController extends Controller
{
    /**
     * @return array{latest_version: ?string, android_url: ?string, ios_url: ?string}
     */
    public function __invoke(): array
    {
        $app = config('concours.mobile_app');
        $version = trim((string) $app['latest_version']);

        return [
            // Une valeur mal saisie ne doit pas déclencher de message.
            'latest_version' => preg_match('/^\d+(\.\d+){0,2}$/', $version) === 1 ? $version : null,
            'android_url' => $app['android_url'] ?: null,
            'ios_url' => $app['ios_url'] ?: null,
        ];
    }
}
