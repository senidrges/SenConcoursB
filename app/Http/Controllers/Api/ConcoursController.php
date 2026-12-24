<?php

namespace App\Http\Controllers\Api;

use App\Enums\PricingMode;
use App\Models\Concours;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ConcoursController extends CatalogueController
{
    protected function model(): string
    {
        return Concours::class;
    }

    protected function relations(): array
    {
        return ['typeConcours', 'ministere', 'niveau'];
    }

    protected function rules(Request $request, ?Model $item): array
    {
        $companyId = $item->company_id ?? $request->input('company_id');
        $required = $item ? 'sometimes' : 'required';

        return [
            'type_concours_id' => [$required, 'uuid', Rule::exists('types_concours', 'id')->where('company_id', $companyId)],
            'ministere_id' => [$required, 'uuid', Rule::exists('ministeres', 'id')->where('company_id', $companyId)],
            'niveau_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('niveaux', 'id')->where('company_id', $companyId)],
            'name' => [$required, 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'pricing_mode' => ['sometimes', Rule::enum(PricingMode::class)],
            'montant' => ['sometimes', 'integer', 'min:0'],
            'inscriptions_ouvertes' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer'],
        ];
    }

    protected function applyFilters(Builder $query, Request $request): void
    {
        $query
            ->when($request->query('type_concours_id'), fn ($query, $id) => $query->where('type_concours_id', $id))
            ->when($request->query('ministere_id'), fn ($query, $id) => $query->where('ministere_id', $id));

        if ($request->has('niveau_id')) {
            $niveauId = $request->query('niveau_id');
            $niveauId === 'null' || $niveauId === ''
                ? $query->whereNull('niveau_id')
                : $query->where('niveau_id', $niveauId);
        }
    }
}
