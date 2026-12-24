<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\FormationResource;
use App\Models\Formation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

/**
 * Formations : packs de concours vendus ensemble.
 */
class FormationController extends CatalogueController
{
    protected function model(): string
    {
        return Formation::class;
    }

    protected function relations(): array
    {
        return ['niveau', 'concours.typeConcours', 'concours.ministere', 'concours.niveau'];
    }

    protected function rules(Request $request, ?Model $item): array
    {
        $companyId = $item->company_id ?? $request->input('company_id');
        $required = $item ? 'sometimes' : 'required';

        return [
            'niveau_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('niveaux', 'id')->where('company_id', $companyId)],
            'name' => [
                $required, 'string', 'max:255',
                Rule::unique('formations')->where('company_id', $companyId)->ignore($item?->getKey()),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon_name' => ['sometimes', 'string', 'max:64'],
            'icon_color' => ['sometimes', 'hex_color'],
            'montant' => [$required, 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer'],
            'concours_ids' => [$required, 'array', 'min:1'],
            'concours_ids.*' => ['uuid', Rule::exists('concours', 'id')->where('company_id', $companyId)],
        ];
    }

    protected function applyFilters(Builder $query, Request $request): void
    {
        if ($request->has('niveau_id')) {
            $niveauId = $request->query('niveau_id');
            $niveauId === 'null' || $niveauId === ''
                ? $query->whereNull('niveau_id')
                : $query->where('niveau_id', $niveauId);
        }
    }

    protected function prepare(array $data, Request $request, ?Model $item): array
    {
        unset($data['concours_ids']);

        return $data;
    }

    protected function afterSave(Model $item, Request $request): void
    {
        if ($request->has('concours_ids')) {
            $item->concours()->sync($request->input('concours_ids'));
        }
    }

    protected function toResource(Model $item): JsonResource
    {
        return FormationResource::make($item);
    }

    protected function toCollection(iterable $items): mixed
    {
        return FormationResource::collection($items);
    }
}
