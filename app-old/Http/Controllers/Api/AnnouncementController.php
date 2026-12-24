<?php

namespace App\Http\Controllers\Api;

use App\Enums\NotificationType;
use App\Http\Controllers\Controller;
use App\Http\Resources\AnnouncementResource;
use App\Models\Announcement;
use App\Models\AnnouncementLike;
use App\Models\CandidateInscription;
use App\Models\Company;
use App\Models\User;
use App\Services\MediaStorage;
use App\Services\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class AnnouncementController extends Controller
{
    public function __construct(private MediaStorage $storage, private Notifier $notifier) {}

    /**
     * Fil d'annonces d'une entreprise, ou toutes les annonces pour la
     * modération du super admin (sans `company_id`).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'company_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);

        $user = $request->user();

        if (isset($data['company_id'])) {
            Gate::authorize('viewContent', Company::findOrFail($data['company_id']));
        } else {
            abort_unless($user->isSuperAdmin(), 403);
        }

        $isModeration = ! isset($data['company_id']) || $user->isStaffOf($data['company_id']);

        $announcements = $this->withFeedData(Announcement::query(), $user)
            ->with('company')
            ->when($data['company_id'] ?? null, fn (Builder $query, string $id) => $query->where('company_id', $id))
            ->when(! $isModeration, fn (Builder $query) => $query->where('is_active', true))
            ->when($isModeration && $request->has('is_active'), fn (Builder $query) => $query->where('is_active', $request->boolean('is_active')))
            ->when($data['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->where('title', 'like', "%{$search}%")
                ->orWhere('content', 'like', "%{$search}%")))
            ->latest()
            ->offset($data['offset'] ?? 0)
            ->limit($data['limit'] ?? 20)
            ->get();

        return AnnouncementResource::collection($announcements);
    }

    public function show(Request $request, string $id): AnnouncementResource
    {
        $announcement = $this->withFeedData(Announcement::query(), $request->user())->findOrFail($id);
        Gate::authorize('view', $announcement);

        return AnnouncementResource::make($announcement);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => ['required', 'uuid'],
            'title' => ['nullable', 'string', 'max:255'],
            'content' => ['required', 'string', 'max:10000'],
            'image' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $company = Company::findOrFail($data['company_id']);
        Gate::authorize('manage', $company);

        $announcement = Announcement::create([
            'company_id' => $company->id,
            'author_id' => $request->user()->id,
            'title' => $data['title'] ?? null,
            'content' => $data['content'],
            'image_path' => $request->hasFile('image')
                ? $this->storage->storePublic($request->file('image'), "announcement-images/{$company->id}")
                : null,
        ]);

        $this->notifyCompanyMembers($announcement, $request->user());

        return $this->show($request, $announcement->id)->response()->setStatusCode(201);
    }

    public function update(Request $request, Announcement $announcement): AnnouncementResource
    {
        Gate::authorize('update', $announcement);

        $data = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'content' => ['sometimes', 'string', 'max:10000'],
            'image' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_image' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($request->hasFile('image')) {
            $data['image_path'] = $this->storage->replacePublic(
                $announcement->image_path,
                $request->file('image'),
                "announcement-images/{$announcement->company_id}",
            );
        } elseif ($request->boolean('remove_image')) {
            $this->storage->deletePublic($announcement->image_path);
            $data['image_path'] = null;
        }

        unset($data['image'], $data['remove_image']);
        $announcement->update($data);

        return $this->show($request, $announcement->id);
    }

    public function destroy(Announcement $announcement): JsonResponse
    {
        Gate::authorize('delete', $announcement);

        $this->storage->deletePublic($announcement->image_path);
        $announcement->delete();

        return response()->json(null, 204);
    }

    /**
     * @return array{liked: bool}
     */
    public function toggleLike(Request $request, Announcement $announcement): array
    {
        Gate::authorize('view', $announcement);

        $like = AnnouncementLike::query()
            ->where('announcement_id', $announcement->id)
            ->where('user_id', $request->user()->id)
            ->first();

        if ($like !== null) {
            $like->delete();

            return ['liked' => false];
        }

        AnnouncementLike::create(['announcement_id' => $announcement->id, 'user_id' => $request->user()->id]);

        return ['liked' => true];
    }

    /**
     * @param  Builder<Announcement>  $query
     * @return Builder<Announcement>
     */
    private function withFeedData(Builder $query, User $user): Builder
    {
        return $query
            ->with('author')
            ->withCount(['likes', 'comments' => fn (Builder $query) => $query->where('is_active', true)])
            ->withExists(['likes as is_liked_by_me' => fn (Builder $query) => $query->where('user_id', $user->id)]);
    }

    private function notifyCompanyMembers(Announcement $announcement, User $author): void
    {
        $candidateIds = CandidateInscription::query()
            ->where('company_id', $announcement->company_id)
            ->where('is_active', true)
            ->pluck('user_id');

        $staffIds = User::query()->where('company_id', $announcement->company_id)->pluck('id');

        $this->notifier->send(
            $candidateIds->merge($staffIds)->reject(fn (string $id) => $id === $author->id),
            NotificationType::NewAnnouncement,
            $announcement->title ?: 'Nouvelle annonce',
            Str::limit($announcement->content, 120),
            ['announcementId' => $announcement->id],
        );
    }
}
