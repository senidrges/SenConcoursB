<?php

namespace App\Models;

use App\Enums\SujetType;
use App\Policies\CompanyContentPolicy;
use Database\Factories\SujetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[UsePolicy(CompanyContentPolicy::class)]
#[Fillable([
    'company_id', 'matiere_id', 'title', 'description', 'type', 'content', 'questions_reponses', 'qcm_questions',
    'file_path', 'file_type', 'file_name', 'montant', 'is_active', 'created_by',
    'is_preparation',
])]
class Sujet extends Model
{
    /** @use HasFactory<SujetFactory> */
    use HasFactory, HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => SujetType::class,
            'questions_reponses' => 'array',
            'qcm_questions' => 'array',
            'montant' => 'integer',
            'is_active' => 'boolean',
            'is_preparation' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Matiere, $this>
     */
    public function matiere(): BelongsTo
    {
        return $this->belongsTo(Matiere::class);
    }
}
