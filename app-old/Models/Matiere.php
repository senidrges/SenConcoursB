<?php

namespace App\Models;

use App\Policies\CompanyContentPolicy;
use Database\Factories\MatiereFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[UsePolicy(CompanyContentPolicy::class)]
#[Fillable([
    'company_id', 'concours_id', 'name', 'description', 'icon_name', 'icon_color', 'icon_path',
    'montant', 'couleur1', 'couleur2', 'is_active', 'display_order', 'created_by',
])]
class Matiere extends Model
{
    /** @use HasFactory<MatiereFactory> */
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
     * @return BelongsTo<Concours, $this>
     */
    public function concours(): BelongsTo
    {
        return $this->belongsTo(Concours::class);
    }

    /**
     * @return HasMany<Sujet, $this>
     */
    public function sujets(): HasMany
    {
        return $this->hasMany(Sujet::class);
    }
}
