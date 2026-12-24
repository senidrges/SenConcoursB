<?php

namespace App\Models;

use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name', 'email', 'logo_path', 'responsible_name', 'responsible_phone',
    'policy_accepted', 'is_active',
])]
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory, HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'policy_accepted' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @return HasMany<CompanyMobileMoney, $this>
     */
    public function mobileMoneyAccounts(): HasMany
    {
        return $this->hasMany(CompanyMobileMoney::class);
    }

    /**
     * @return HasMany<CandidateInscription, $this>
     */
    public function inscriptions(): HasMany
    {
        return $this->hasMany(CandidateInscription::class);
    }
}
