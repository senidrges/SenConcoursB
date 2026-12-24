<?php

namespace App\Jobs;

use App\Models\AppNotification;
use App\Models\PushToken;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/**
 * Relaie une notification in-app vers les appareils du destinataire via
 * l'API Expo Push, et désactive les jetons rejetés par Expo.
 */
class SendPushNotification implements ShouldQueue
{
    use Queueable;

    private const BATCH_SIZE = 100;

    private const INVALID_TOKEN_ERRORS = ['DeviceNotRegistered', 'InvalidCredentials', 'MessageTooBig'];

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public string $notificationId) {}

    public function handle(): void
    {
        $notification = AppNotification::find($this->notificationId);

        if ($notification === null) {
            return;
        }

        $tokens = PushToken::query()
            ->where('user_id', $notification->user_id)
            ->where('is_active', true)
            ->where('token', 'like', 'ExponentPushToken%')
            ->pluck('token');

        foreach ($tokens->chunk(self::BATCH_SIZE) as $batch) {
            $messages = $batch->values()->map(fn (string $token): array => [
                'to' => $token,
                'sound' => 'default',
                'title' => $notification->title,
                'body' => $notification->body,
                'data' => $notification->data ?? (object) [],
                'priority' => 'high',
                'channelId' => 'default',
            ]);

            $response = Http::acceptJson()
                ->timeout(15)
                ->when(config('services.expo.access_token'), fn ($request, $token) => $request->withToken($token))
                ->post(config('services.expo.push_url'), $messages->all())
                ->throw();

            $this->deactivateRejectedTokens($batch->values()->all(), $response->json('data', []));
        }
    }

    /**
     * @param  list<string>  $tokens
     * @param  array<int, array<string, mixed>>  $tickets
     */
    private function deactivateRejectedTokens(array $tokens, array $tickets): void
    {
        $rejected = collect($tickets)
            ->filter(fn (array $ticket): bool => ($ticket['status'] ?? null) === 'error'
                && in_array($ticket['details']['error'] ?? null, self::INVALID_TOKEN_ERRORS, true))
            ->keys()
            ->map(fn (int $index): ?string => $tokens[$index] ?? null)
            ->filter();

        if ($rejected->isNotEmpty()) {
            PushToken::query()->whereIn('token', $rejected)->update(['is_active' => false]);
        }
    }
}
