<?php

namespace App\Models;

use App\Enums\PaymentProvider;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Clés du compte marchand d'un centre. Les secrets sont chiffrés en base et ne
 * sont jamais renvoyés par l'API.
 */
#[Fillable(['company_id', 'provider', 'public_key', 'secret_key', 'webhook_secret'])]
class CompanyPaymentCredential extends Model
{
    use HasUuids;

    protected $hidden = ['secret_key', 'webhook_secret'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => PaymentProvider::class,
            'secret_key' => 'encrypted',
            'webhook_secret' => 'encrypted',
        ];
    }

    public function isSandbox(): bool
    {
        return str_starts_with($this->public_key, 'pk_test_');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
