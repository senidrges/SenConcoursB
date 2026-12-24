<?php

namespace App\Http\Resources;

use App\Models\Formation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Formation
 */
class FormationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'niveau_id' => $this->niveau_id,
            'name' => $this->name,
            'description' => $this->description,
            'icon_name' => $this->icon_name,
            'icon_color' => $this->icon_color,
            'montant' => $this->montant,
            'is_active' => $this->is_active,
            'display_order' => $this->display_order,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'niveau' => $this->whenLoaded('niveau'),
            'concours' => $this->whenLoaded('concours', fn () => $this->concours->makeHidden('pivot')),
            'concours_count' => $this->concours_count
                ?? ($this->relationLoaded('concours') ? $this->concours->count() : 0),
        ];
    }
}
