<?php

namespace Tests\Feature;

use Tests\TestCase;

class AppVersionTest extends TestCase
{
    public function test_the_configured_version_is_public(): void
    {
        config(['concours.mobile_app.latest_version' => '1.2.0']);

        $this->getJson('/api/v1/app-version')
            ->assertOk()
            ->assertJsonPath('latest_version', '1.2.0')
            ->assertJsonStructure(['latest_version', 'android_url', 'ios_url']);
    }

    public function test_an_empty_or_invalid_version_announces_nothing(): void
    {
        foreach ([null, '', 'v2', '1.2.x'] as $version) {
            config(['concours.mobile_app.latest_version' => $version]);

            $this->getJson('/api/v1/app-version')->assertOk()->assertJsonPath('latest_version', null);
        }
    }
}
