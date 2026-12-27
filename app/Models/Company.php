<?php

namespace App\Models;

use App\Enums\CompanyValidationStatus;
use App\Enums\PaymentProvider;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'name', 'email', 'logo_path', 'responsible_name', 'responsible_phone',
    'policy_accepted', 'is_active', 'phone', 'latitude', 'longitude', 'join_code',
    'validation_status', 'created_via', 'validated_at', 'validated_by', 'enabled_payment_providers',
    'preparation_concours_id',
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
            'latitude' => 'float',
            'longitude' => 'float',
            'validation_status' => CompanyValidationStatus::class,
            'validated_at' => 'datetime',
            'enabled_payment_providers' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Company $company): void {
            $company->join_code ??= self::generateJoinCode();
        });
    }

    /**
     * Centres visibles des candidats.
     *
     * @param  Builder<Company>  $query
     */
    public function scopeOpenToCandidates(Builder $query): void
    {
        $query->where('is_active', true)->where('validation_status', CompanyValidationStatus::Validated);
    }

    /**
     * Modes activés par le super admin et réellement disponibles. Sans réglage,
     * seul le paiement manuel est activé.
     *
     * @return list<string>
     */
    public function activePaymentProviders(): array
    {
        return array_values(array_intersect(
            $this->enabled_payment_providers ?? [PaymentProvider::ManualMomo->value],
            array_column(PaymentProvider::available(), 'value'),
        ));
    }

    public function acceptsPaymentProvider(PaymentProvider $provider): bool
    {
        return in_array($provider->value, $this->activePaymentProviders(), true);
    }

    /**
     * @return HasOne<CompanyPaymentCredential, $this>
     */
    public function sebpayCredentials(): HasOne
    {
        return $this->hasOne(CompanyPaymentCredential::class)->where('provider', PaymentProvider::Sebpay);
    }

    /**
     * Code de rattachement unique, sans caractères ambigus (0/O, 1/I/L).
     */
    private static function generateJoinCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

        do {
            $code = implode('', array_map(fn (): string => $alphabet[random_int(0, strlen($alphabet) - 1)], range(1, 6)));
        } while (self::query()->where('join_code', $code)->exists());

        return $code;
    }

    /**
     * Concours unique de la préparation annuelle, null tant qu'elle n'est pas activée.
     *
     * @return BelongsTo<Concours, $this>
     */
    public function preparationConcours(): BelongsTo
    {
        return $this->belongsTo(Concours::class, 'preparation_concours_id');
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
