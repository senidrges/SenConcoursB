<?php

namespace App\Models;

use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'company_id', 'full_name', 'email', 'phone', 'password', 'role',
    'avatar_path', 'pin_hash', 'biometric_enabled', 'is_active',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'biometric_enabled' => 'boolean',
            'is_active' => 'boolean',
            'free_access' => 'boolean',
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
     * @return HasMany<CandidateInscription, $this>
     */
    public function inscriptions(): HasMany
    {
        return $this->hasMany(CandidateInscription::class);
    }

    /**
     * @return HasMany<Paiement, $this>
     */
    public function paiements(): HasMany
    {
        return $this->hasMany(Paiement::class);
    }

    /**
     * @return HasMany<PushToken, $this>
     */
    public function pushTokens(): HasMany
    {
        return $this->hasMany(PushToken::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === UserRole::SuperAdmin;
    }

    /**
     * Le super admin plateforme ou un administrateur de l'entreprise donnée.
     */
    public function canManageCompany(?string $companyId): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $companyId !== null
            && $this->company_id === $companyId
            && $this->role->isManager();
    }

    /**
     * Membre du personnel de l'entreprise, ou super admin.
     */
    public function isStaffOf(?string $companyId): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $companyId !== null
            && $this->company_id === $companyId
            && $this->role->isStaff();
    }

    /**
     * Peut consulter le catalogue d'une entreprise : personnel ou candidat inscrit.
     */
    public function canViewCompanyContent(?string $companyId): bool
    {
        if ($companyId === null) {
            return false;
        }

        if ($this->isStaffOf($companyId)) {
            return true;
        }

        return $this->inscriptions()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->exists();
    }
}
