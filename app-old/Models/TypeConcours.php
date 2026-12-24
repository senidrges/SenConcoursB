<?php

namespace App\Models;

use App\Policies\CompanyContentPolicy;
use Database\Factories\TypeConcoursFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[UsePolicy(CompanyContentPolicy::class)]
#[Table('types_concours')]
#[Fillable(['company_id', 'name', 'description', 'icon_name', 'icon_color', 'is_active', 'display_order', 'created_by'])]
class TypeConcours extends Model
{
    /** @use HasFactory<TypeConcoursFactory> */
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
