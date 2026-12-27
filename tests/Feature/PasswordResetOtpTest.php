<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\PasswordResetCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class PasswordResetOtpTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'reset@example.com';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->user = User::factory()->create(['email' => self::EMAIL]);
    }

    public function test_password_is_reset_with_the_emailed_code(): void
    {
        $this->user->createToken('old-device');

        $this->requestCode('Reset@Example.com')->assertOk()->assertExactJson(['resend_in' => 60, 'expires_in' => 600]);

        $token = $this->verify($this->lastCode())->assertOk()->json('token');

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token, 'email' => self::EMAIL, 'password' => 'nouveau-mot-de-passe',
        ])->assertNoContent();

        $this->assertSame(0, $this->user->tokens()->count());
        $this->postJson('/api/v1/auth/login', ['email' => self::EMAIL, 'password' => 'nouveau-mot-de-passe'])->assertOk();
    }

    public function test_code_works_only_once(): void
    {
        $this->requestCode();
        $code = $this->lastCode();

        $this->verify($code)->assertOk();
        $this->verify($code)->assertStatus(410);

        $this->requestCode()->assertOk()->assertJsonPath('expires_in', 600);
        Notification::assertSentToTimes($this->user, PasswordResetCode::class, 2);
    }

    public function test_code_expires_and_a_new_one_can_be_requested(): void
    {
        $this->requestCode();
        $code = $this->lastCode();

        $this->travel(601)->seconds();
        $this->verify($code)->assertStatus(410);

        $this->requestCode()->assertOk();
        $this->verify($this->lastCode())->assertOk();
    }

    public function test_resending_waits_one_minute_and_replaces_the_code(): void
    {
        $this->requestCode();
        $first = $this->lastCode();

        $this->travel(20)->seconds();
        $this->requestCode()->assertOk()->assertExactJson(['resend_in' => 40, 'expires_in' => 580]);
        Notification::assertSentToTimes($this->user, PasswordResetCode::class, 1);

        $this->travel(41)->seconds();
        $this->requestCode()->assertOk()->assertJsonPath('resend_in', 60);
        Notification::assertSentToTimes($this->user, PasswordResetCode::class, 2);

        $second = $this->lastCode();
        if ($first !== $second) {
            $this->verify($first)->assertUnprocessable();
        }
        $this->verify($second)->assertOk();
    }

    public function test_code_is_blocked_after_five_wrong_attempts(): void
    {
        $this->requestCode();
        $code = $this->lastCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->verify($wrong)->assertUnprocessable()->assertJsonPath('message', 'Code incorrect. Il vous reste 4 essais.');
        foreach (range(1, 3) as $ignored) {
            $this->verify($wrong)->assertUnprocessable();
        }
        $this->verify($wrong)->assertStatus(410);
        $this->verify($code)->assertStatus(410);

        // Les essais de code n'entament pas le quota de la connexion.
        foreach (range(1, 9) as $ignored) {
            $this->postJson('/api/v1/auth/login', ['email' => self::EMAIL, 'password' => 'faux'])->assertUnprocessable();
        }

        // Pas d'attente imposée après un blocage.
        $this->requestCode()->assertOk();
        Notification::assertSentToTimes($this->user, PasswordResetCode::class, 2);
        $this->verify($this->lastCode())->assertOk();
    }

    public function test_sends_are_limited_per_hour(): void
    {
        foreach (range(1, 5) as $ignored) {
            $this->requestCode()->assertOk();
            $this->travel(61)->seconds();
        }

        $this->requestCode()->assertTooManyRequests();
        Notification::assertSentToTimes($this->user, PasswordResetCode::class, 5);
    }

    public function test_unknown_email_gets_the_same_answers(): void
    {
        $this->requestCode('inconnu@example.com')->assertOk()->assertExactJson(['resend_in' => 60, 'expires_in' => 600]);
        $this->verify('123456', 'inconnu@example.com')->assertUnprocessable()
            ->assertJsonPath('message', 'Code incorrect. Il vous reste 4 essais.');

        Notification::assertNothingSent();
    }

    public function test_failed_delivery_is_reported_and_can_be_retried_at_once(): void
    {
        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP indisponible'));
        $this->requestCode()->assertUnprocessable();

        Notification::fake();
        $this->requestCode()->assertOk();
        Notification::assertSentToTimes($this->user, PasswordResetCode::class, 1);
    }

    public function test_email_contains_the_code(): void
    {
        $mail = (new PasswordResetCode('012345', 10))->toMail($this->user);

        $this->assertStringContainsString('012345', (string) $mail->render());
        $this->assertStringContainsString('10 minutes', (string) $mail->render());
    }

    private function requestCode(string $email = self::EMAIL): TestResponse
    {
        return $this->postJson('/api/v1/auth/password-otp', ['email' => $email]);
    }

    private function verify(string $code, string $email = self::EMAIL): TestResponse
    {
        return $this->postJson('/api/v1/auth/password-otp/verify', ['email' => $email, 'code' => $code]);
    }

    private function lastCode(): string
    {
        return Notification::sent($this->user, PasswordResetCode::class)->last()->code;
    }
}
