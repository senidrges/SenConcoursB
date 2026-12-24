<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\MatiereResource;
use App\Models\Matiere;
use App\Services\MediaStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

class MatiereController extends CatalogueController
{
    public function __construct(private MediaStorage $storage) {}

    protected function model(): string
    {
        return Matiere::class;
    }

    protected function relations(): array
    {
        return ['concours'];
    }

    protected function rules(Request $request, ?Model $item): array
    {
        $companyId = $item->company_id ?? $request->input('company_id');

        return [
            'concours_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('concours', 'id')->where('company_id', $companyId)],
            'name' => [$item ? 'sometimes' : 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon_name' => ['sometimes', 'string', 'max:64'],
            'icon_color' => ['sometimes', 'hex_color'],
            'icon' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'montant' => ['sometimes', 'integer', 'min:0'],
            'couleur1' => ['sometimes', 'nullable', 'hex_color'],
            'couleur2' => ['sometimes', 'nullable', 'hex_color'],
            'is_active' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer'],
        ];
    }

    protected function applyFilters(Builder $query, Request $request): void
    {
        if (! $request->has('concours_id')) {
            return;
        }

        $concoursId = $request->query('concours_id');

        if ($concoursId === 'null' || $concoursId === '') {
            $query->whereNull('concours_id');
        } elseif ($request->boolean('include_universal')) {
            $query->where(fn (Builder $query) => $query->where('concours_id', $concoursId)->orWhereNull('concours_id'));
        } else {
            $query->where('concours_id', $concoursId);
        }
    }

    protected function prepare(array $data, Request $request, ?Model $item): array
    {
        if ($request->hasFile('icon')) {
            $data['icon_path'] = $this->storage->replacePublic($item?->icon_path, $request->file('icon'), 'matiere-icons');
        }

        unset($data['icon']);

        return $data;
    }

    protected function beforeDelete(Model $item): void
    {
        $this->storage->deletePublic($item->icon_path);
    }

    protected function toResource(Model $item): JsonResource
    {
        return MatiereResource::make($item);
    }

    protected function toCollection(iterable $items): mixed
    {
        return MatiereResource::collection($items);
    }
}
