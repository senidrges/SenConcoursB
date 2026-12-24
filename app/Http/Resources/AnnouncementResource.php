<?php

namespace App\Http\Resources;

use App\Models\Announcement;
use App\Services\MediaStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Attend les agrégats `likes_count`, `comments_count` et `is_liked_by_me`
 * (voir le scope de requête du contrôleur).
 *
 * @mixin Announcement
 */
class AnnouncementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'author_id' => $this->author_id,
            'title' => $this->title,
            'content' => $this->content,
            'image_url' => app(MediaStorage::class)->publicUrl($this->image_path),
            'is_active' => $this->is_active,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'author' => UserSummaryResource::make($this->whenLoaded('author')),
            'company' => CompanySummaryResource::make($this->whenLoaded('company')),
            'likes_count' => (int) ($this->likes_count ?? 0),
            'comments_count' => (int) ($this->comments_count ?? 0),
            'is_liked_by_me' => (bool) ($this->is_liked_by_me ?? false),
        ];
    }
}
