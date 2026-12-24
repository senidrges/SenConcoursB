<?php

namespace App\Models;

use App\Policies\CompanyContentPolicy;
use Database\Factories\FormationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[UsePolicy(CompanyContentPolicy::class)]
#[Fillable([
    'company_id', 'niveau_id', 'name', 'description', 'icon_name', 'icon_color',
    'montant', 'is_active', 'display_order', 'created_by',
])]
class Formation extends Model
{
    /** @use HasFactory<FormationFactory> */
    use HasFactory, HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'montant' => 'integer',
            'is_active' => 'boolean',
            'display_order' => 'integer',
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
     * @return BelongsTo<Niveau, $this>
     */
    public function niveau(): BelongsTo
    {
        return $this->belongsTo(Niveau::class);
    }

    /**
     * @return BelongsToMany<Concours, $this>
     */
    public function concours(): BelongsToMany
    {
        return $this->belongsToMany(Concours::class, 'formation_concours');
    }
}
