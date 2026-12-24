<?php

namespace App\Http\Resources;

use App\Models\Company;
use App\Services\MediaStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Company
 */
class CompanyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'logo_url' => app(MediaStorage::class)->publicUrl($this->logo_path),
            'responsible_name' => $this->responsible_name,
            'responsible_phone' => $this->responsible_phone,
            'policy_accepted' => $this->policy_accepted,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
