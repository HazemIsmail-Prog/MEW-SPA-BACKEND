<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexCorrespondenceRequest;
use App\Http\Requests\Api\V1\StoreCorrespondenceRequest;
use App\Http\Requests\Api\V1\UpdateCorrespondenceRelationsRequest;
use App\Http\Requests\Api\V1\UpdateCorrespondenceRequest;
use App\Http\Resources\Api\V1\CorrespondenceResource;
use App\Models\Correspondence;
use App\Models\User;
use App\Support\DateSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CorrespondenceController extends Controller
{
    /**
     * Relations loaded for single-correspondence responses (details page
     * shapes: rich parents/children cards).
     *
     * @var array<int, string>
     */
    private const DETAIL_RELATIONS = [
        'projects', 'users', 'tags', 'steps', 'uncompletedSteps',
        'parents', 'parents.sender', 'parents.receiver', 'parents.projects', 'parents.users', 'parents.steps', 'parents.uncompletedSteps', 'parents.parents',
        'children', 'children.sender', 'children.receiver', 'children.projects', 'children.users', 'children.steps', 'children.uncompletedSteps', 'children.parents',
        'sender', 'receiver', 'creator', 'creator.parties',
    ];

    public function index(IndexCorrespondenceRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $authPartyId = $request->user()->party_id;

        // Status filters consider the whole subtree: a correspondence is pending
        // when it or any descendant has an uncompleted step. Precompute the
        // ids of every correspondence that is an ancestor of a pending step
        // (including the correspondence owning the step) in one recursive query.
        // UNION (not UNION ALL) dedups diamonds so the walk always ends.
        $statuses = $filters['statuses'] ?? [];
        $subtreePendingIds = null;

        if ($statuses !== [] && ! (in_array('completed', $statuses, true) && in_array('pending', $statuses, true))) {
            $subtreePendingIds = collect(DB::select(
                'WITH RECURSIVE ancestors(id) AS (
                    SELECT correspondence_id FROM steps WHERE is_completed = 0
                    UNION
                    SELECT r.parent_id FROM correspondence_relations r
                    INNER JOIN ancestors a ON a.id = r.child_id
                )
                SELECT id FROM ancestors'
            ))->pluck('id')->map(fn ($id): int => (int) $id)->all();
        }

        $correspondences = Correspondence::query()
            ->with(['creator', 'creator.parties', 'projects', 'users', 'tags', 'steps', 'uncompletedSteps', 'parents', 'children', 'children.parents', 'children.sender', 'children.receiver', 'children.projects', 'children.users', 'children.steps', 'children.uncompletedSteps', 'sender', 'receiver'])
            ->withCount('attachments')
            ->withCount(['attachments as incomplete_attachments_count' => fn (Builder $query) => $query->whereNull('verified_at')])
            ->when($authPartyId !== null, fn (Builder $query) => $query->where(function (Builder $query) use ($authPartyId): void {
                $query->where('to_id', $authPartyId)->orWhere('from_id', $authPartyId);
            }))
            ->when(! $request->user()->hasPermission('correspondences.viewAll'), fn (Builder $query) => $query->whereHas(
                'projects',
                fn (Builder $projectQuery) => $projectQuery->whereIn('projects.id', $request->user()->projects()->pluck('projects.id'))
            ))
            ->when(filled($filters['search'] ?? null), function (Builder $query) use ($filters): void {
                $search = (string) $filters['search'];
                $like = '%'.$search.'%';
                $dateSearch = DateSearch::normalize($search);
                $dateLike = $dateSearch !== null ? '%'.$dateSearch.'%' : null;

                $query->where(function (Builder $query) use ($like, $dateLike): void {
                    $query->whereAny(['subject', 'content', 'notes', 'ref_no', 'party_ref_no'], 'LIKE', $like)
                        ->orWhereHas('steps', function (Builder $stepQuery) use ($like): void {
                            $stepQuery->where('action', 'LIKE', $like);
                        });

                    $datePatterns = $dateLike !== null && $dateLike !== $like ? [$like, $dateLike] : [$like];

                    foreach ($datePatterns as $pattern) {
                        $query->orWhere(function (Builder $query) use ($pattern): void {
                            $query->whereAny(['ref_date', 'party_ref_date', 'created_at'], 'LIKE', $pattern)
                                ->orWhereHas('steps', function (Builder $stepQuery) use ($pattern): void {
                                    $stepQuery->where(function (Builder $stepQuery) use ($pattern): void {
                                        $stepQuery->where('date', 'LIKE', $pattern)
                                            ->orWhere('created_at', 'LIKE', $pattern);
                                    });
                                });
                        });
                    }
                });
            })
            ->when(filled($filters['project_ids'] ?? null), fn (Builder $query) => $query->whereHas(
                'projects',
                fn (Builder $projectQuery) => $projectQuery->whereIn('projects.id', $filters['project_ids'])
            ))
            ->when(filled($filters['party_ids'] ?? null), function (Builder $query) use ($filters, $authPartyId): void {
                $query->where(function (Builder $query) use ($filters, $authPartyId): void {
                    $query->where(function (Builder $query) use ($authPartyId): void {
                        $query->where('to_id', $authPartyId)->orWhere('from_id', $authPartyId);
                    })->where(function (Builder $query) use ($filters): void {
                        $query->whereIn('to_id', $filters['party_ids'])
                            ->orWhereIn('from_id', $filters['party_ids']);
                    });
                });
            })
            ->when(filled($filters['follower_ids'] ?? null), fn (Builder $query) => $query->whereHas(
                'users',
                fn (Builder $userQuery) => $userQuery->whereIn('users.id', $filters['follower_ids'])
            ))
            ->when(filled($filters['tag_ids'] ?? null), fn (Builder $query) => $query->whereHas(
                'tags',
                fn (Builder $tagQuery) => $tagQuery->whereIn('tags.id', $filters['tag_ids'])
            ))
            ->when(
                filled($filters['types'] ?? null)
                && ! (in_array('incoming', $filters['types'], true) && in_array('outgoing', $filters['types'], true)),
                function (Builder $query) use ($filters, $authPartyId): void {
                    $ownColumn = in_array('incoming', $filters['types'], true) ? 'to_id' : 'from_id';
                    $otherColumn = $ownColumn === 'to_id' ? 'from_id' : 'to_id';

                    $query->where(function (Builder $query) use ($ownColumn, $otherColumn, $authPartyId): void {
                        if ($authPartyId !== null) {
                            $query->where(function (Builder $query) use ($ownColumn, $otherColumn, $authPartyId): void {
                                $query->where("correspondences.{$ownColumn}", $authPartyId)
                                    ->where("correspondences.{$otherColumn}", '!=', $authPartyId);
                            })->orWhere(function (Builder $query) use ($ownColumn, $otherColumn, $authPartyId): void {
                                $query->where("correspondences.{$ownColumn}", '!=', $authPartyId)
                                    ->where("correspondences.{$otherColumn}", '!=', $authPartyId)
                                    ->whereExists(function ($existsQuery) use ($ownColumn): void {
                                        $existsQuery->from('party_user')
                                            ->whereColumn('party_user.user_id', 'correspondences.created_by')
                                            ->whereColumn('party_user.party_id', "correspondences.{$ownColumn}");
                                    })->whereNotExists(function ($existsQuery) use ($otherColumn): void {
                                        $existsQuery->from('party_user')
                                            ->whereColumn('party_user.user_id', 'correspondences.created_by')
                                            ->whereColumn('party_user.party_id', "correspondences.{$otherColumn}");
                                    });
                            });
                        } else {
                            $query->whereExists(function ($existsQuery) use ($ownColumn): void {
                                $existsQuery->from('party_user')
                                    ->whereColumn('party_user.user_id', 'correspondences.created_by')
                                    ->whereColumn('party_user.party_id', "correspondences.{$ownColumn}");
                            })->whereNotExists(function ($existsQuery) use ($otherColumn): void {
                                $existsQuery->from('party_user')
                                    ->whereColumn('party_user.user_id', 'correspondences.created_by')
                                    ->whereColumn('party_user.party_id', "correspondences.{$otherColumn}");
                            });
                        }
                    });
                }
            )
            ->when($filters['roots_only'] ?? false, fn (Builder $query) => $query->whereDoesntHave('parents'))
            ->when(filled($filters['parent_id'] ?? null), fn (Builder $query) => $query->whereHas(
                'parents',
                fn (Builder $parentQuery) => $parentQuery->whereKey($filters['parent_id'])
            ))
            ->when($filters['has_children'] ?? false, fn (Builder $query) => $query->has('children'))
            ->when($subtreePendingIds !== null && in_array('pending', $statuses, true), fn (Builder $query) => $query->whereIn('correspondences.id', $subtreePendingIds))
            ->when($subtreePendingIds !== null && in_array('completed', $statuses, true), fn (Builder $query) => $query->whereNotIn('correspondences.id', $subtreePendingIds))
            ->when(($filters['orderBy'] ?? null) === 'updated_at', fn (Builder $query) => $query->orderByRaw(
                'COALESCE((SELECT MAX(steps.updated_at) FROM steps WHERE steps.correspondence_id = correspondences.id), correspondences.created_at) DESC'
            ), fn (Builder $query) => $query->orderBy('created_at', 'desc'))
            ->paginate($filters['per_page'] ?? 30);

        $this->attachBatchedHierarchyData($correspondences->getCollection());

        return CorrespondenceResource::collection($correspondences);
    }

    /**
     * Precompute parent ids, ancestor ids and subtree step counts for a
     * page of correspondences from one pluck of all relation pairs (then
     * per-document BFS in PHP) instead of per-document walks in the
     * resource. Results are stashed as model attributes the resource
     * picks up; single-correspondence responses keep the resource's
     * own queries.
     *
     * @param  Collection<int, Correspondence>  $pageCorrespondences
     */
    private function attachBatchedHierarchyData(Collection $pageCorrespondences): void
    {
        if ($pageCorrespondences->isEmpty()) {
            return;
        }

        $relationRows = DB::table('correspondence_relations')->get(['parent_id', 'child_id']);

        $parentsByChild = [];
        $childrenByParent = [];

        foreach ($relationRows as $row) {
            $parentsByChild[(int) $row->child_id][] = (int) $row->parent_id;
            $childrenByParent[(int) $row->parent_id][] = (int) $row->child_id;
        }

        $ancestorIdsFor = function (int $correspondenceId) use ($parentsByChild): array {
            $ids = [];
            $seen = [$correspondenceId => true];
            $queue = [$correspondenceId];

            while ($queue !== []) {
                $currentId = array_shift($queue);

                foreach ($parentsByChild[$currentId] ?? [] as $parentId) {
                    if (! isset($seen[$parentId])) {
                        $seen[$parentId] = true;
                        $ids[] = $parentId;
                        $queue[] = $parentId;
                    }
                }
            }

            return $ids;
        };

        $subtreeIdsByCorrespondence = [];
        $allSubtreeIds = [];

        foreach ($pageCorrespondences as $correspondence) {
            $subtreeIds = [(int) $correspondence->id];
            $seen = [(int) $correspondence->id => true];
            $queue = [(int) $correspondence->id];

            while ($queue !== []) {
                $currentId = array_shift($queue);

                foreach ($childrenByParent[$currentId] ?? [] as $childId) {
                    if (! isset($seen[$childId])) {
                        $seen[$childId] = true;
                        $subtreeIds[] = $childId;
                        $queue[] = $childId;
                    }
                }
            }

            $subtreeIdsByCorrespondence[$correspondence->id] = $subtreeIds;
            $allSubtreeIds = array_merge($allSubtreeIds, $subtreeIds);
        }

        $stepStats = DB::table('steps')
            ->whereIn('correspondence_id', array_unique($allSubtreeIds))
            ->selectRaw('correspondence_id, COUNT(*) AS total, COALESCE(SUM(CASE WHEN is_completed THEN 1 ELSE 0 END), 0) AS completed')
            ->groupBy('correspondence_id')
            ->get()
            ->keyBy('correspondence_id');

        foreach ($pageCorrespondences as $correspondence) {
            $completed = 0;
            $total = 0;

            foreach ($subtreeIdsByCorrespondence[$correspondence->id] as $subtreeId) {
                $stats = $stepStats->get($subtreeId);
                $total += (int) ($stats->total ?? 0);
                $completed += (int) ($stats->completed ?? 0);
            }

            $correspondence->setAttribute('parent_ids', $parentsByChild[(int) $correspondence->id] ?? []);
            $correspondence->setAttribute('ancestor_ids', $ancestorIdsFor((int) $correspondence->id));
            $correspondence->setAttribute('steps_progress', [
                'completed' => $completed,
                'pending' => $total - $completed,
                'total' => $total,
            ]);
        }
    }

    public function show(Request $request, Correspondence $correspondence): CorrespondenceResource
    {
        abort_unless($request->user()?->can('view', $correspondence) ?? false, 403);

        return new CorrespondenceResource($correspondence->load(self::DETAIL_RELATIONS));
    }

    public function store(StoreCorrespondenceRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $partyId = $request->user()?->party_id;
        $type = $validated['type'] ?? null;

        $correspondence = DB::transaction(function () use ($validated, $partyId, $type): Correspondence {
            $data = Arr::except($validated, ['project_ids', 'follow_ids', 'tag_ids', 'parent_ids', 'child_ids', 'type']);

            if ($partyId) {
                if ($type === 'incoming') {
                    $data['to_id'] = $partyId;
                }

                if ($type === 'outgoing') {
                    $data['from_id'] = $partyId;
                }
            }

            $correspondence = Correspondence::create($data);
            $correspondence->projects()->sync($validated['project_ids']);
            $correspondence->users()->sync($validated['follow_ids'] ?? []);
            $correspondence->tags()->sync($validated['tag_ids'] ?? []);

            if (array_key_exists('parent_ids', $validated)) {
                $correspondence->parents()->sync(array_map('intval', $validated['parent_ids'] ?? []));
            }

            if (array_key_exists('child_ids', $validated)) {
                $correspondence->children()->sync(array_map('intval', $validated['child_ids'] ?? []));
            }

            return $correspondence;
        });

        return (new CorrespondenceResource($correspondence->load(self::DETAIL_RELATIONS)))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateCorrespondenceRequest $request, Correspondence $correspondence): CorrespondenceResource
    {
        $validated = $request->validated();

        DB::transaction(function () use ($validated, $correspondence): void {
            $correspondence->update(Arr::except($validated, ['project_ids', 'follow_ids', 'tag_ids', 'parent_ids', 'child_ids', 'created_at', 'type']));

            if (filled($validated['created_at'] ?? null)) {
                $correspondence->created_at = Carbon::parse($validated['created_at'])->format('Y-m-d H:i:s');
                $correspondence->save();
            }
            $correspondence->projects()->sync($validated['project_ids']);
            $correspondence->users()->sync($validated['follow_ids'] ?? []);
            $correspondence->tags()->sync($validated['tag_ids'] ?? []);

            if (array_key_exists('parent_ids', $validated)) {
                $correspondence->parents()->sync(array_map('intval', $validated['parent_ids'] ?? []));
            }

            if (array_key_exists('child_ids', $validated)) {
                $correspondence->children()->sync(array_map('intval', $validated['child_ids'] ?? []));
            }

        });

        return new CorrespondenceResource($correspondence->load(self::DETAIL_RELATIONS));
    }

    public function updateRelations(UpdateCorrespondenceRelationsRequest $request, Correspondence $correspondence): CorrespondenceResource
    {
        $validated = $request->validated();

        DB::transaction(function () use ($validated, $correspondence): void {
            if (array_key_exists('parent_ids', $validated)) {
                $correspondence->parents()->sync(array_map('intval', $validated['parent_ids'] ?? []));
            }

            if (array_key_exists('child_ids', $validated)) {
                $correspondence->children()->sync(array_map('intval', $validated['child_ids'] ?? []));
            }

        });

        return new CorrespondenceResource($correspondence->load(self::DETAIL_RELATIONS));
    }

    public function attachParent(Request $request, Correspondence $correspondence): CorrespondenceResource
    {
        abort_unless($request->user()?->can('assignParent', $correspondence) ?? false, 403);

        $validated = $request->validate([
            'parent_id' => ['required', 'integer', 'exists:correspondences,id'],
        ]);

        $parentId = (int) $validated['parent_id'];

        if ($parentId === $correspondence->id) {
            throw ValidationException::withMessages(['parent_id' => 'لا يمكن جعل المراسلة أباً لنفسه.']);
        }

        $parent = Correspondence::query()->findOrFail($parentId);

        if ($parent->hasAncestor($correspondence->id)) {
            throw ValidationException::withMessages(['parent_id' => 'لا يمكن تعيين أحد الأحفاد أباً لهذه المراسلة.']);
        }

        if (! $this->isVisibleToUser($parent, $request->user())) {
            throw ValidationException::withMessages(['parent_id' => 'The selected correspondence is not available.']);
        }

        $correspondence->parents()->syncWithoutDetaching($parentId);

        return new CorrespondenceResource($correspondence->load(self::DETAIL_RELATIONS));
    }

    public function detachParent(Request $request, Correspondence $correspondence, Correspondence $parent): CorrespondenceResource
    {
        abort_unless($request->user()?->can('assignParent', $correspondence) ?? false, 403);

        $correspondence->parents()->detach($parent->id);

        return new CorrespondenceResource($correspondence->load(self::DETAIL_RELATIONS));
    }

    public function destroy(Request $request, Correspondence $correspondence): JsonResponse
    {
        abort_unless($request->user()?->can('delete', $correspondence) ?? false, 403);

        $correspondence->delete();

        return response()->json(['message' => 'Correspondence deleted successfully']);
    }

    private function isVisibleToUser(Correspondence $correspondence, ?User $user): bool
    {
        if ($user === null || $user->hasPermission('correspondences.viewAll')) {
            return true;
        }

        return $correspondence->projects()
            ->whereIn('projects.id', $user->projects()->pluck('projects.id'))
            ->exists();
    }
}
