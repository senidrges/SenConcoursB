<?php

namespace App\Http\Controllers\Api;

use App\Enums\NotificationType;
use App\Http\Controllers\Controller;
use App\Http\Resources\CommentResource;
use App\Models\Announcement;
use App\Models\AnnouncementComment;
use App\Models\CommentLike;
use App\Services\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class CommentController extends Controller
{
    public function __construct(private Notifier $notifier) {}

    /**
     * Commentaires d'une annonce, organisés en fil (premier niveau + réponses).
     */
    public function index(Request $request, Announcement $announcement): AnonymousResourceCollection
    {
        Gate::authorize('view', $announcement);

        $comments = AnnouncementComment::query()
            ->where('announcement_id', $announcement->id)
            ->where('is_active', true)
            ->with('author')
            ->withCount('likes')
            ->withExists(['likes as is_liked_by_me' => fn (Builder $query) => $query->where('user_id', $request->user()->id)])
            ->oldest()
            ->get();

        $repliesByParent = $comments->whereNotNull('parent_id')->groupBy('parent_id');

        $threads = $comments
            ->whereNull('parent_id')
            ->each(fn (AnnouncementComment $comment) => $comment->setRelation(
                'replies',
                $repliesByParent->get($comment->id, collect())->values(),
            ))
            ->values();

        return CommentResource::collection($threads);
    }

    public function store(Request $request, Announcement $announcement): JsonResponse
    {
        Gate::authorize('view', $announcement);

        $data = $request->validate([
            'content' => ['required', 'string', 'max:5000'],
            'parent_id' => ['nullable', 'uuid'],
        ]);

        $parent = isset($data['parent_id'])
            ? AnnouncementComment::query()->where('announcement_id', $announcement->id)->findOrFail($data['parent_id'])
            : null;

        $comment = AnnouncementComment::create([
            'announcement_id' => $announcement->id,
            'parent_id' => $parent?->id,
            'user_id' => $request->user()->id,
            'content' => $data['content'],
        ]);

        $this->notifyParticipants($comment, $announcement, $parent);

        return CommentResource::make($comment->load('author'))->response()->setStatusCode(201);
    }

    public function destroy(AnnouncementComment $comment): JsonResponse
    {
        Gate::authorize('delete', $comment);

        $comment->delete();

        return response()->json(null, 204);
    }

    /**
     * @return array{liked: bool}
     */
    public function toggleLike(Request $request, AnnouncementComment $comment): array
    {
        Gate::authorize('view', $comment);

        $userId = $request->user()->id;
        $like = CommentLike::query()->where('comment_id', $comment->id)->where('user_id', $userId)->first();

        if ($like !== null) {
            $like->delete();

            return ['liked' => false];
        }

        CommentLike::create(['comment_id' => $comment->id, 'user_id' => $userId]);

        if ($comment->user_id !== $userId) {
            $this->notifier->send(
                [$comment->user_id],
                NotificationType::CommentLike,
                'Nouveau j’aime',
                sprintf('%s aime votre commentaire.', $request->user()->full_name),
                ['announcementId' => $comment->announcement_id, 'commentId' => $comment->id],
            );
        }

        return ['liked' => true];
    }

    private function notifyParticipants(AnnouncementComment $comment, Announcement $announcement, ?AnnouncementComment $parent): void
    {
        $authorName = $comment->author->full_name;
        $excerpt = Str::limit($comment->content, 120);
        $data = ['announcementId' => $announcement->id, 'commentId' => $comment->id];

        if ($parent !== null && $parent->user_id !== $comment->user_id) {
            $this->notifier->send([$parent->user_id], NotificationType::CommentReply, "{$authorName} vous a répondu", $excerpt, $data);
        }

        $announcementAuthorAlreadyNotified = $parent?->user_id === $announcement->author_id;

        if ($announcement->author_id !== $comment->user_id && ! $announcementAuthorAlreadyNotified) {
            $this->notifier->send([$announcement->author_id], NotificationType::NewComment, "{$authorName} a commenté votre annonce", $excerpt, $data);
        }
    }
}
