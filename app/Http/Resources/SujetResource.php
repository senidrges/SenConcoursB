<?php

namespace App\Http\Resources;

use App\Models\Sujet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Sujet sans son contenu : utilisable dans les listes et pour les visiteurs
 * qui n'ont pas encore payé. Voir {@see SujetContentResource}.
 *
 * @mixin Sujet
 */
class SujetResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'matiere_id' => $this->matiere_id,
            'company_id' => $this->company_id,
            'title' => $this->title,
            'description' => $this->description,
            'type' => $this->type,
            'content' => null,
            'questions_reponses' => null,
            'qcm_questions' => null,
            'file_url' => null,
            'file_type' => $this->file_type,
            'file_name' => $this->file_name,
            'montant' => $this->montant,
            'is_active' => $this->is_active,
            'is_preparation' => $this->is_preparation ?? true,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
