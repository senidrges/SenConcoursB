<?php

namespace App\Http\Resources;

use App\Models\Matiere;
use App\Services\MediaStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Matiere
 */
class MatiereResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'concours_id' => $this->concours_id,
            'name' => $this->name,
            'description' => $this->description,
            'icon_name' => $this->icon_name,
            'icon_color' => $this->icon_color,
            'icon_url' => app(MediaStorage::class)->publicUrl($this->icon_path),
            'montant' => $this->montant,
            'couleur1' => $this->couleur1,
            'couleur2' => $this->couleur2,
            'is_active' => $this->is_active,
            'display_order' => $this->display_order,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'concours' => $this->whenLoaded('concours'),
        ];
    }
}
