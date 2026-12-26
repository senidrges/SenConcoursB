<?php

namespace App\Http\Resources;

use App\Models\Sujet;
use App\Services\MediaStorage;
use Illuminate\Http\Request;

/**
 * Sujet avec son contenu complet : à n'utiliser qu'après contrôle d'accès.
 *
 * @mixin Sujet
 */
class SujetContentResource extends SujetResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'content' => $this->content,
            'questions_reponses' => $this->questions_reponses,
            'qcm_questions' => $this->qcm_questions,
            'file_url' => app(MediaStorage::class)->sujetFileUrl($this->resource),
        ];
    }
}
