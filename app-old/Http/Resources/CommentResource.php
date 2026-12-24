<?php

namespace App\Http\Resources;

use App\Models\AnnouncementComment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AnnouncementComment
 */
class CommentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'announcement_id' => $this->announcement_id,
            'parent_id' => $this->parent_id,
            'user_id' => $this->user_id,
            'content' => $this->content,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'author' => UserSummaryResource::make($this->whenLoaded('author')),
            'likes_count' => (int) ($this->likes_count ?? 0),
            'is_liked_by_me' => (bool) ($this->is_liked_by_me ?? false),
            'replies' => $this->when(
                $this->relationLoaded('replies'),
                fn () => CommentResource::collection($this->getRelation('replies')),
            ),
        ];
    }
}
