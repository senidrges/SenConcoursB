<?php

namespace App\Models;

use App\Enums\PaymentNetwork;
use App\Policies\CompanyContentPolicy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[UsePolicy(CompanyContentPolicy::class)]
#[Table('company_mobile_money')]
#[Fillable(['company_id', 'network', 'phone_number', 'account_name', 'ussd_code', 'is_active'])]
class CompanyMobileMoney extends Model
{
    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'network' => PaymentNetwork::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
