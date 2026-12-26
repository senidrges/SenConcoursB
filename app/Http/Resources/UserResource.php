<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\MediaStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isSelf = $request->user()?->id === $this->id;

        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'full_name' => $this->full_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'avatar_url' => app(MediaStorage::class)->publicUrl($this->avatar_path),
            'role' => $this->role,
            'pin_hash' => $this->when($isSelf, $this->pin_hash),
            'biometric_enabled' => $this->biometric_enabled,
            'is_active' => $this->is_active,
            'free_access' => $this->free_access ?? false,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'company' => CompanySummaryResource::make($this->whenLoaded('company')),
        ];
    }
}
