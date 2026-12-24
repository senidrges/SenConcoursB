<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Jobs\SendPushNotification;
use App\Models\AppNotification;
use Illuminate\Support\Collection;

/**
 * Crée les notifications in-app et déclenche leur envoi en push.
 */
class Notifier
{
    /**
     * @param  iterable<int, string>  $userIds
     * @param  array<string, mixed>  $data
     */
    public function send(iterable $userIds, NotificationType $type, string $title, string $body, array $data = []): void
    {
        $recipientIds = Collection::make($userIds)->filter()->unique()->values();

        foreach ($recipientIds as $userId) {
            $notification = AppNotification::create([
                'user_id' => $userId,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'data' => ['type' => $type->value, ...$data],
            ]);

            SendPushNotification::dispatch($notification->id)->afterCommit();
        }
    }
}
