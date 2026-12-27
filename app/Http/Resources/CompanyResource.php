<?php

namespace App\Http\Resources;

use App\Enums\CompanyValidationStatus;
use App\Enums\PaymentProvider;
use App\Models\Company;
use App\Services\MediaStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Company
 */
class CompanyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'logo_url' => app(MediaStorage::class)->publicUrl($this->logo_path),
            'responsible_name' => $this->responsible_name,
            'responsible_phone' => $this->responsible_phone,
            'policy_accepted' => $this->policy_accepted,
            'is_active' => $this->is_active,
            'phone' => $this->phone,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'join_code' => $this->when($request->user()?->isStaffOf($this->id) ?? false, $this->join_code),
            'validation_status' => $this->validation_status ?? CompanyValidationStatus::Validated,
            'created_via' => $this->created_via ?? 'admin',
            'validated_at' => $this->validated_at,
            'validated_by' => $this->validated_by,
            'enabled_payment_providers' => $this->activePaymentProviders(),
            'available_payment_providers' => PaymentProvider::available(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
