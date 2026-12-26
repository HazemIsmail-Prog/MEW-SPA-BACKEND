<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\StepResource;
use App\Models\Correspondence;
use App\Models\User;
use App\Support\DateSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FollowUpController extends Controller
{
    /**
     * Users shown in the follow-ups picker, with their pending counts.
     * Regular users only get themselves; superAdmins, admins and managers
     * get every user.
     */
    public function users(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('viewAny', Correspondence::class), 403);

        $canViewAll = $request->user()->canViewAllFollowUps();

        $users = User::query()
            ->when(! $canViewAll, function (Builder $query) use ($request): void {
                $query->whereKey($request->user()->id);
            })
            ->withCount(['followedCorrespondences as pending_follow_ups_count' => function (Builder $query): void {
                $query->has('uncompletedSteps');
            }])
            ->orderBy('name')
            ->get(['id', 'name', 'username']);

        return response()->json([
            'data' => $users->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'pending_follow_ups_count' => $user->pending_follow_ups_count,
            ])->values(),
            'meta' => [
                'can_view_all' => $canViewAll,
                'current_user_id' => $request->user()->id,
            ],
        ]);
    }

    /**
     * Pending correspondences (those with at least one uncompleted step)
     * followed by the target user. Regular users are always forced to
     * their own follow-ups, whatever user_id they send.
     */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('viewAny', Correspondence::class), 403);

        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $targetUserId = $request->user()->id;

        if ($request->user()->canViewAllFollowUps() && filled($validated['user_id'] ?? null)) {
            $targetUserId = (int) $validated['user_id'];
        }

        $correspondences = Correspondence::query()
            ->with(['projects', 'users', 'steps', 'uncompletedSteps', 'sender', 'receiver'])
            ->whereHas('users', function (Builder $query) use ($targetUserId): void {
                $query->where('users.id', $targetUserId);
            })
            ->has('uncompletedSteps')
            ->when(filled($validated['search'] ?? null), function (Builder $query) use ($validated): void {
                $search = (string) $validated['search'];
                $like = '%'.$search.'%';
                $dateSearch = DateSearch::normalize($search);
                $dateLike = $dateSearch !== null ? '%'.$dateSearch.'%' : null;

                $query->where(function (Builder $query) use ($like, $dateLike): void {
                    $query->whereAny(['subject', 'content', 'notes', 'ref_no', 'party_ref_no'], 'LIKE', $like)
                        ->orWhereHas('uncompletedSteps', function (Builder $stepQuery) use ($like): void {
                            $stepQuery->where('action', 'LIKE', $like);
                        });

                    $datePatterns = $dateLike !== null && $dateLike !== $like ? [$like, $dateLike] : [$like];

                    foreach ($datePatterns as $pattern) {
                        $query->orWhere(function (Builder $query) use ($pattern): void {
                            $query->whereAny(['ref_date', 'party_ref_date', 'created_at'], 'LIKE', $pattern)
                                ->orWhereHas('uncompletedSteps', function (Builder $stepQuery) use ($pattern): void {
                                    $stepQuery->where(function (Builder $stepQuery) use ($pattern): void {
                                        $stepQuery->where('date', 'LIKE', $pattern)
                                            ->orWhere('created_at', 'LIKE', $pattern);
                                    });
                                });
                        });
                    }
                });
            })
            ->orderBy('created_at', 'desc')
            ->paginate($validated['per_page'] ?? 30);

        $viewerPartyId = $request->user()?->loadMissing('parties')->party_id;

        $correspondences->through(fn (Correspondence $correspondence): array => $this->followUpItem($correspondence, $viewerPartyId));

        return response()->json([
            'data' => $correspondences->items(),
            'links' => [
                'first' => $correspondences->url(1),
                'last' => $correspondences->url($correspondences->lastPage()),
                'prev' => $correspondences->previousPageUrl(),
                'next' => $correspondences->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $correspondences->currentPage(),
                'from' => $correspondences->firstItem(),
                'last_page' => $correspondences->lastPage(),
                'per_page' => $correspondences->perPage(),
                'to' => $correspondences->lastItem(),
                'total' => $correspondences->total(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function followUpItem(Correspondence $correspondence, ?int $viewerPartyId = null): array
    {
        $pendingCount = $correspondence->uncompletedSteps->count();
        $completedCount = $correspondence->steps->where('is_completed', true)->count();
        $subtreePending = $this->subtreePendingCount($correspondence->id);

        return [
            'id' => $correspondence->id,
            'subject' => $correspondence->subject,
            'title' => $correspondence->subject,
            'type' => $correspondence->derivedType($viewerPartyId),
            'ref_no' => $correspondence->ref_no,
            'party_ref_no' => $correspondence->party_ref_no,
            'ref_date' => $correspondence->ref_date?->format('Y-m-d'),
            'party_ref_date' => $correspondence->party_ref_date?->format('Y-m-d'),
            'from_id' => $correspondence->from_id,
            'to_id' => $correspondence->to_id,
            'sender' => $correspondence->sender !== null
                ? ['id' => $correspondence->sender->id, 'name' => $correspondence->sender->name]
                : null,
            'receiver' => $correspondence->receiver !== null
                ? ['id' => $correspondence->receiver->id, 'name' => $correspondence->receiver->name]
                : null,
            'projects' => $correspondence->projects
                ->map(fn ($project): array => ['id' => $project->id, 'name' => $project->name])
                ->values(),
            'project_ids' => $correspondence->projects->pluck('id')->values(),
            'follow_ids' => $correspondence->users->pluck('id')->values(),
            'followers' => $correspondence->users
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])
                ->values(),
            'alert_after' => $correspondence->alert_after,
            'alertable' => $correspondence->created_at !== null
                && $correspondence->alert_after > 0
                && $correspondence->created_at->copy()->startOfDay()->diffInDays(now()->startOfDay()) >= $correspondence->alert_after
                && $subtreePending > 0,
            'completed_steps_count' => $completedCount,
            'pending_steps_count' => $pendingCount,
            'uncompleted_steps' => StepResource::collection(
                $correspondence->uncompletedSteps->sortBy('order')->values()
            ),
            'created_at' => $correspondence->created_at,
            'updated_at' => $correspondence->updated_at,
        ];
    }

    private function subtreePendingCount(int $correspondenceId): int
    {
        $row = DB::selectOne(
            <<<'SQL'
                WITH RECURSIVE subtree(id) AS (
                    SELECT id FROM correspondences WHERE id = ?
                    UNION
                    SELECT r.child_id FROM correspondence_relations r
                    INNER JOIN subtree s ON r.parent_id = s.id
                )
                SELECT COUNT(*) AS pending
                FROM steps
                WHERE steps.correspondence_id IN (SELECT id FROM subtree)
                  AND steps.is_completed = false
                SQL,
            [$correspondenceId],
        );

        return (int) ($row->pending ?? 0);
    }
}
