<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentNetwork;
use App\Models\CompanyMobileMoney;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Numéros marchands Mobile Money d'une entreprise.
 */
class MobileMoneyController extends CatalogueController
{
    protected function model(): string
    {
        return CompanyMobileMoney::class;
    }

    protected function searchable(): array
    {
        return ['phone_number', 'account_name'];
    }

    protected function rules(Request $request, ?Model $item): array
    {
        $companyId = $item->company_id ?? $request->input('company_id');
        $network = $request->input('network', $item?->network?->value);

        return [
            'network' => [$item ? 'sometimes' : 'required', Rule::enum(PaymentNetwork::class)],
            'phone_number' => [
                $item ? 'sometimes' : 'required', 'string', 'max:32',
                Rule::unique('company_mobile_money')
                    ->where('company_id', $companyId)
                    ->where('network', $network)
                    ->ignore($item?->getKey()),
            ],
            'account_name' => ['nullable', 'string', 'max:255'],
            'ussd_code' => ['nullable', 'string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepare(array $data, Request $request, ?Model $item): array
    {
        foreach (['account_name', 'ussd_code'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = trim((string) $data[$field]) ?: null;
            }
        }

        return $data;
    }

    protected function applyOrdering(Builder $query): void
    {
        $query->orderBy('network');
    }
}
