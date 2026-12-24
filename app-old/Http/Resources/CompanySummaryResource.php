<?php

namespace App\Http\Resources;

use App\Models\Company;
use App\Services\MediaStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Company
 */
class CompanySummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'logo_url' => app(MediaStorage::class)->publicUrl($this->logo_path),
            'is_active' => $this->is_active,
        ];
    }
}
