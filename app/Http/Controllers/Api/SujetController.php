<?php

namespace App\Http\Controllers\Api;

use App\Enums\SujetType;
use App\Http\Resources\SujetContentResource;
use App\Http\Resources\SujetResource;
use App\Models\Matiere;
use App\Models\Sujet;
use App\Services\MediaStorage;
use App\Services\SujetAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SujetController extends CatalogueController
{
    public function __construct(private MediaStorage $storage, private SujetAccess $access) {}

    protected function model(): string
    {
        return Sujet::class;
    }

    protected function searchable(): array
    {
        return ['title', 'description'];
    }

    protected function resolveCompanyId(Request $request): ?string
    {
        if ($matiereId = $request->query('matiere_id')) {
            return Matiere::query()->whereKey($matiereId)->value('company_id');
        }

        return parent::resolveCompanyId($request);
    }

    protected function rules(Request $request, ?Model $item): array
    {
        $companyId = $item->company_id ?? $request->input('company_id');
        $required = $item ? 'sometimes' : 'required';

        return [
            'matiere_id' => [$required, 'uuid', Rule::exists('matieres', 'id')->where('company_id', $companyId)],
            'title' => [$required, 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => [$required, Rule::enum(SujetType::class)],
            'content' => ['nullable', 'string'],
            'questions_reponses' => ['nullable', 'array'],
            'questions_reponses.*.question' => ['required', 'string'],
            'questions_reponses.*.reponse' => ['nullable', 'string'],
            'qcm_questions' => ['nullable', 'array'],
            'qcm_questions.*.id' => ['required', 'string', 'max:64'],
            'qcm_questions.*.question' => ['required', 'string'],
            'qcm_questions.*.choices' => ['required', 'array', 'min:2'],
            'qcm_questions.*.choices.*.id' => ['required', 'string', 'max:8'],
            'qcm_questions.*.choices.*.text' => ['required', 'string'],
            'qcm_questions.*.correct_choice_id' => ['required', 'string', 'max:8'],
            'qcm_questions.*.explanation' => ['nullable', 'string'],
            'file' => ['sometimes', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png,webp', 'max:30720'],
            // Nom réel du fichier : l'app l'envoie sous un nom ASCII (Android).
            'original_file_name' => ['nullable', 'string', 'max:255'],
            'montant' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'is_preparation' => ['sometimes', 'boolean'],
        ];
    }

    protected function applyFilters(Builder $query, Request $request): void
    {
        $query
            ->when($request->query('matiere_id'), fn ($query, $id) => $query->where('matiere_id', $id))
            ->when($request->has('is_preparation'), fn ($query) => $query->where('is_preparation', $request->boolean('is_preparation')))
            ->when($request->query('type'), fn ($query, $type) => $query->where('type', $type));
    }

    protected function applyOrdering(Builder $query): void
    {
        $query->latest();
    }

    protected function prepare(array $data, Request $request, ?Model $item): array
    {
        // Un sujet vendu à part sans prix serait gratuit pour tous.
        $isPreparation = (bool) ($data['is_preparation'] ?? $item?->is_preparation ?? true);

        if (! $isPreparation && (int) ($data['montant'] ?? $item?->montant ?? 0) < 1) {
            throw ValidationException::withMessages(['montant' => 'Indiquez le prix de ce sujet vendu à part.']);
        }

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $this->storage->deletePrivate($item?->file_path);

            $data['file_path'] = $this->storage->storePrivate($file, 'sujets');
            $data['file_name'] = ($data['original_file_name'] ?? null) ?: $file->getClientOriginalName();
            $data['file_type'] = $file->getMimeType();
        }

        unset($data['file'], $data['original_file_name']);

        return $data;
    }

    protected function beforeDelete(Model $item): void
    {
        $this->storage->deletePrivate($item->file_path);
    }

    protected function toResource(Model $item): JsonResource
    {
        return SujetContentResource::make($item);
    }

    protected function toCollection(iterable $items): mixed
    {
        return SujetResource::collection($items);
    }

    /**
     * Le contenu n'est renvoyé qu'au personnel ou aux candidats y ayant accès.
     */
    public function show(Request $request, string $id): JsonResource
    {
        $sujet = Sujet::findOrFail($id);
        Gate::authorize('view', $sujet);

        return $this->access->hasAccess($sujet, $request->user())
            ? SujetContentResource::make($sujet)
            : SujetResource::make($sujet);
    }

    /**
     * Sujet, matière, concours et verdict d'accès, pour l'écran de lecture.
     *
     * @return array<string, mixed>
     */
    public function access(Request $request, Sujet $sujet): array
    {
        Gate::authorize('view', $sujet);
        $sujet->load('matiere.concours');

        $verdict = $this->access->evaluate($sujet, $request->user());

        return [
            'sujet' => $verdict['has_access'] ? SujetContentResource::make($sujet) : SujetResource::make($sujet),
            'matiere' => $sujet->matiere ? JsonResource::make($sujet->matiere->withoutRelations()) : null,
            'concours' => $sujet->matiere?->concours,
            'hasAccess' => $verdict['has_access'],
            'reason' => $verdict['reason'],
            'pricingMode' => $verdict['pricing_mode'],
            'montantRequired' => $verdict['montant_required'],
        ];
    }

    /**
     * Téléchargement du fichier via URL signée (vérifiée par le middleware).
     */
    public function file(Sujet $sujet): StreamedResponse
    {
        abort_if($sujet->file_path === null, 404);

        return Storage::disk(MediaStorage::PRIVATE_DISK)->response(
            $sujet->file_path,
            $sujet->file_name,
            ['Content-Type' => $sujet->file_type ?? 'application/octet-stream'],
        );
    }
}
