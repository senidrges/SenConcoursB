<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);

        $notifications = AppNotification::query()
            ->where('user_id', $request->user()->id)
            ->latest()
            ->offset($data['offset'] ?? 0)
            ->limit($data['limit'] ?? 30)
            ->get();

        return JsonResource::collection($notifications);
    }

    /**
     * @return array{count: int}
     */
    public function unreadCount(Request $request): array
    {
        return [
            'count' => AppNotification::query()
                ->where('user_id', $request->user()->id)
                ->where('is_read', false)
                ->count(),
        ];
    }

    public function markRead(Request $request, AppNotification $notification): JsonResponse
    {
        abort_unless($notification->user_id === $request->user()->id, 403);

        $notification->update(['is_read' => true]);

        return response()->json(null, 204);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        AppNotification::query()
            ->where('user_id', $request->user()->id)
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json(null, 204);
    }
}
