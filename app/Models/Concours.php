<?php

namespace App\Models;

use App\Enums\PricingMode;
use App\Policies\CompanyContentPolicy;
use Database\Factories\ConcoursFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[UsePolicy(CompanyContentPolicy::class)]
#[Table('concours')]
#[Fillable([
    'company_id', 'type_concours_id', 'ministere_id', 'niveau_id', 'name', 'description',
    'pricing_mode', 'montant', 'inscriptions_ouvertes', 'is_active', 'display_order', 'created_by',
    'session_ends_on',
])]
class Concours extends Model
{
    /** @use HasFactory<ConcoursFactory> */
    use HasFactory, HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pricing_mode' => PricingMode::class,
            'montant' => 'integer',
            'inscriptions_ouvertes' => 'boolean',
            'is_active' => 'boolean',
            'display_order' => 'integer',
            'session_ends_on' => 'date:Y-m-d',
        ];
    }

    /**
     * Le dernier jour de la session est inclus.
     */
    public function isSessionClosed(): bool
    {
        return $this->session_ends_on !== null && $this->session_ends_on->endOfDay()->isPast();
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<TypeConcours, $this>
     */
    public function typeConcours(): BelongsTo
    {
        return $this->belongsTo(TypeConcours::class);
    }

    /**
     * @return BelongsTo<Ministere, $this>
     */
    public function ministere(): BelongsTo
    {
        return $this->belongsTo(Ministere::class);
    }

    /**
     * @return BelongsTo<Niveau, $this>
     */
    public function niveau(): BelongsTo
    {
        return $this->belongsTo(Niveau::class);
    }

    /**
     * @return HasMany<Matiere, $this>
     */
    public function matieres(): HasMany
    {
        return $this->hasMany(Matiere::class);
    }

    /**
     * @return BelongsToMany<Formation, $this>
     */
    public function formations(): BelongsToMany
    {
        return $this->belongsToMany(Formation::class, 'formation_concours');
    }
}
