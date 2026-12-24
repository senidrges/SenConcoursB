<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\MediaStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Identité d'un utilisateur vue par un tiers (auteur d'annonce, payeur…).
 * Les coordonnées ne sont visibles que du personnel et du super admin.
 *
 * @mixin User
 */
class UserSummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $canSeeContact = $viewer !== null && ($viewer->isSuperAdmin() || $viewer->role->isStaff());

        return [
            'id' => $this->id,
            'full_name' => $this->full_name,
            'email' => $this->when($canSeeContact, $this->email),
            'phone' => $this->when($canSeeContact, $this->phone),
            'avatar_url' => app(MediaStorage::class)->publicUrl($this->avatar_path),
        ];
    }
}
