<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Comportement commun des éléments de catalogue rattachés à une entreprise :
 * liste filtrée par entreprise, recherche, tri, CRUD et activation en masse.
 *
 * Les candidats ne voient que les éléments actifs.
 */
abstract class CatalogueController extends Controller
{
    /**
     * @return class-string<Model>
     */
    abstract protected function model(): string;

    /**
     * Règles de validation ; `$item` est null à la création.
     *
     * @return array<string, mixed>
     */
    abstract protected function rules(Request $request, ?Model $item): array;

    /**
     * @return list<string>
     */
    protected function searchable(): array
    {
        return ['name', 'description'];
    }

    /**
     * @return list<string>
     */
    protected function relations(): array
    {
        return [];
    }

    /**
     * Entreprise dont on liste les éléments.
     */
    protected function resolveCompanyId(Request $request): ?string
    {
        return $request->query('company_id');
    }

    /**
     * @param  Builder<Model>  $query
     */
    protected function applyFilters(Builder $query, Request $request): void {}

    /**
     * @param  Builder<Model>  $query
     */
    protected function applyOrdering(Builder $query): void
    {
        $query->orderBy('display_order')->orderBy('name');
    }

    /**
     * Transforme les données validées avant enregistrement (fichiers, etc.).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function prepare(array $data, Request $request, ?Model $item): array
    {
        return $data;
    }

    protected function afterSave(Model $item, Request $request): void {}

    protected function beforeDelete(Model $item): void {}

    protected function toResource(Model $item): JsonResource
    {
        return JsonResource::make($item);
    }

    /**
     * @param  iterable<int, Model>  $items
     */
    protected function toCollection(iterable $items): mixed
    {
        return JsonResource::collection($items);
    }

    public function index(Request $request): mixed
    {
        $validated = $request->validate([
            'company_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $companyId = $this->resolveCompanyId($request);
        abort_if($companyId === null, 422, 'Le paramètre company_id est requis.');

        $company = Company::findOrFail($companyId);
        Gate::authorize('viewContent', $company);

        $query = $this->model()::query()
            ->with($this->relations())
            ->where('company_id', $company->id);

        if (! $request->user()->isStaffOf($company->id)) {
            $query->where('is_active', true);
        } elseif ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($search = $validated['search'] ?? null) {
            $query->where(function (Builder $query) use ($search): void {
                foreach ($this->searchable() as $column) {
                    $query->orWhere($column, 'like', "%{$search}%");
                }
            });
        }

        $this->applyFilters($query, $request);
        $this->applyOrdering($query);

        return $this->toCollection($query->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => ['required', 'uuid', 'exists:companies,id'],
            ...$this->rules($request, null),
        ]);

        Gate::authorize('manage', Company::findOrFail($data['company_id']));

        $item = DB::transaction(function () use ($data, $request): Model {
            $item = $this->model()::create([
                ...$this->prepare($data, $request, null),
                'created_by' => $request->user()->id,
            ]);
            $this->afterSave($item, $request);

            return $item;
        });

        return $this->toResource($item->load($this->relations()))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $id): JsonResource
    {
        $item = $this->model()::with($this->relations())->findOrFail($id);
        Gate::authorize('view', $item);

        return $this->toResource($item);
    }

    public function update(Request $request, string $id): JsonResource
    {
        $item = $this->model()::findOrFail($id);
        Gate::authorize('update', $item);

        $data = $request->validate($this->rules($request, $item));

        DB::transaction(function () use ($item, $data, $request): void {
            $item->update($this->prepare($data, $request, $item));
            $this->afterSave($item, $request);
        });

        return $this->toResource($item->refresh()->load($this->relations()));
    }

    public function destroy(string $id): JsonResponse
    {
        $item = $this->model()::findOrFail($id);
        Gate::authorize('delete', $item);

        try {
            $this->beforeDelete($item);
            $item->delete();
        } catch (QueryException) {
            throw new BusinessRuleException(
                'Suppression impossible : cet élément est encore utilisé. Supprimez ou désactivez d’abord les éléments qui en dépendent.',
                409,
            );
        }

        return response()->json(null, 204);
    }

    public function toggleActive(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['uuid'],
            'is_active' => ['required', 'boolean'],
        ]);

        $items = $this->model()::query()->whereIn('id', $data['ids'])->get();
        $items->each(fn (Model $item) => Gate::authorize('update', $item));

        $this->model()::query()->whereIn('id', $items->modelKeys())->update(['is_active' => $data['is_active']]);

        return response()->json(null, 204);
    }
}
