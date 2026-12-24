<?php

namespace App\Models;

use App\Policies\CompanyContentPolicy;
use Database\Factories\MinistereFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[UsePolicy(CompanyContentPolicy::class)]
#[Table('ministeres')]
#[Fillable(['company_id', 'name', 'description', 'is_active', 'display_order', 'created_by'])]
class Ministere extends Model
{
    /** @use HasFactory<MinistereFactory> */
    use HasFactory, HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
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
     * @return HasMany<Concours, $this>
     */
    public function concours(): HasMany
    {
        return $this->hasMany(Concours::class);
    }
}
