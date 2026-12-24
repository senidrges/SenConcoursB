<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_candidate_can_register_and_receives_a_token(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'full_name' => 'Awa Diop',
            'email' => 'Awa@Example.com',
            'phone' => '771234567',
            'password' => 'secret123',
        ]);

        $response->assertCreated()
            ->assertJsonPath('user.email', 'awa@example.com')
            ->assertJsonPath('user.role', 'candidat')
            ->assertJsonStructure(['token']);
    }

    public function test_registration_cannot_grant_an_admin_role(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'full_name' => 'Pirate',
            'email' => 'pirate@example.com',
            'phone' => '770000000',
            'password' => 'secret123',
            'role' => 'super_admin',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
    }

    public function test_user_can_login_and_fetch_profile(): void
    {
        $user = User::factory()->create(['email' => 'moussa@example.com', 'pin_hash' => str_repeat('a', 64)]);

        $token = $this->postJson('/api/v1/auth/login', ['email' => 'moussa@example.com', 'password' => 'password'])
            ->assertOk()
            ->json('token');

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('pin_hash', str_repeat('a', 64));
    }

    public function test_login_fails_with_wrong_password(): void
    {
        User::factory()->create(['email' => 'moussa@example.com']);

        $this->postJson('/api/v1/auth/login', ['email' => 'moussa@example.com', 'password' => 'wrong'])
            ->assertUnprocessable();
    }

    public function test_deactivated_user_cannot_login(): void
    {
        User::factory()->inactive()->create(['email' => 'off@example.com']);

        $this->postJson('/api/v1/auth/login', ['email' => 'off@example.com', 'password' => 'password'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Votre compte est désactivé.');
    }

    public function test_logout_revokes_the_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('mobile')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_password_can_be_reset_with_the_emailed_token(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'reset@example.com']);
        $user->createToken('old-device');

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'reset@example.com'])->assertOk();

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => 'reset@example.com',
            'password' => 'nouveau-mot-de-passe',
        ])->assertNoContent();

        $this->postJson('/api/v1/auth/login', ['email' => 'reset@example.com', 'password' => 'nouveau-mot-de-passe'])
            ->assertOk();
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_reset_link_redirects_to_the_mobile_app(): void
    {
        $this->get('/reset-password/abc123?email=a%40b.com')
            ->assertRedirect('concours://reset-password?token=abc123&email=a%40b.com');
    }
}
