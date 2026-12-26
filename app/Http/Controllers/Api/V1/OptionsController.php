<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Correspondence;
use App\Models\Meeting;
use App\Models\Party;
use App\Models\Permission;
use App\Models\Project;
use App\Models\Tag;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OptionsController extends Controller
{
    /**
     * Minimal id/name lists for frontend dropdowns and filters.
     *
     * The management list endpoints are policy-restricted (e.g. regular
     * users cannot list projects), but every screen needs these reference
     * lists, so they are exposed read-only to any authenticated user.
     */
    public function permissions(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasPermission('users.permissions') ?? false, 403);

        $order = array_flip(PermissionCatalog::names());

        return response()->json([
            'data' => Permission::query()
                ->get(['id', 'name', 'label', 'group'])
                ->sortBy(fn (Permission $permission): int => $order[$permission->name] ?? PHP_INT_MAX)
                ->map(fn (Permission $permission): array => [
                    'id' => $permission->id,
                    'name' => $permission->name,
                    'label' => $permission->label,
                    'group' => $permission->group,
                ])
                ->values(),
        ]);
    }

    public function projects(): JsonResponse
    {
        return response()->json([
            'data' => Project::query()
                ->withCount('correspondences')
                ->orderByDesc('correspondences_count')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Project $project) => ['id' => $project->id, 'name' => $project->name])
                ->values(),
        ]);
    }

    public function parties(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json([
            'data' => Party::query()
                ->withCount(['sentCorrespondences', 'receivedCorrespondences'])
                ->when(filled($validated['search'] ?? null), fn ($query) => $query->where('name', 'like', '%'.$validated['search'].'%'))
                ->orderByRaw('(sent_correspondences_count + received_correspondences_count) desc')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Party $party) => ['id' => $party->id, 'name' => $party->name])
                ->values(),
        ]);
    }

    public function correspondences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'exclude_correspondence_id' => ['nullable', 'integer', 'exists:correspondences,id'],
            'assignable_to' => ['nullable', 'integer', 'exists:correspondences,id'],
            'suggest_for' => ['nullable', 'integer', 'exists:correspondences,id'],
            'suggest_mode' => ['nullable', 'string', 'in:parent,child'],
        ]);

        $request->user()?->loadMissing('parties');
        $viewerPartyId = $request->user()?->party_id;

        if (filled($validated['suggest_for'] ?? null)) {
            $target = Correspondence::query()
                ->with(['projects:id,name', 'parents:id,subject,ref_no', 'children:id', 'creator:id', 'creator.parties:id,name'])
                ->findOrFail($validated['suggest_for']);

            return response()->json([
                'data' => $this->correspondenceSuggestions($request, $target, $validated['suggest_mode'] ?? 'parent', $viewerPartyId),
            ]);
        }

        $excludeIds = [];

        // Candidates for a new/existing parent: anything except the
        // correspondence itself and its whole subtree (a descendant
        // cannot become its ancestor).
        if (filled($validated['exclude_correspondence_id'] ?? null)) {
            $excludeIds = Correspondence::query()->find($validated['exclude_correspondence_id'])?->subtreeIds()
                ?? [(int) $validated['exclude_correspondence_id']];
        }

        // Candidates to become children of `assignable_to`: additionally
        // exclude all of its ancestors (a DAG can reach them from above).
        if (filled($validated['assignable_to'] ?? null)) {
            $parent = Correspondence::query()->find($validated['assignable_to']);

            $excludeIds = array_values(array_unique([
                ...$excludeIds,
                ...($parent?->subtreeIds() ?? []),
                ...($parent?->ancestorIds() ?? []),
            ]));
        }

        return response()->json([
            'data' => Correspondence::query()
                ->with([
                    'sender:id,name',
                    'receiver:id,name',
                    'creator:id', 'creator.parties:id,name',
                    'projects:id,name',
                    'parents:id,subject,ref_no',
                    'parents.parents:id,subject,ref_no',
                ])
                ->withCount('children')
                ->when(filled($validated['search'] ?? null), function ($query) use ($validated): void {
                    $query->where(function ($query) use ($validated): void {
                        $query->whereAny(['subject', 'content', 'notes', 'ref_no', 'party_ref_no'], 'LIKE', '%'.$validated['search'].'%')
                            ->orWhereRelation('steps', 'action', 'like', '%'.$validated['search'].'%');
                    });
                })
                ->when($excludeIds !== [], fn ($query) => $query->whereNotIn('id', $excludeIds))
                ->orderByDesc('created_at')
                ->limit(50)
                ->get(['id', 'subject', 'from_id', 'to_id', 'ref_no', 'party_ref_no', 'ref_date', 'party_ref_date', 'created_at', 'content'])
                ->map(fn (Correspondence $correspondence): array => $this->correspondenceOption($correspondence, null, [], $viewerPartyId))
                ->values(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function correspondenceOption(Correspondence $correspondence, ?int $score = null, array $reasons = [], ?int $viewerPartyId = null): array
    {
        $date = static function (mixed $value): ?string {
            if ($value instanceof \DateTimeInterface) {
                return $value->format('Y-m-d');
            }

            return $value === null ? null : (string) $value;
        };

        $breadcrumbParts = [];

        foreach ($correspondence->parents as $parent) {
            foreach ($parent->parents as $grandparent) {
                $breadcrumbParts[] = $grandparent->ref_no ?: $grandparent->subject;
            }
            $breadcrumbParts[] = $parent->ref_no ?: $parent->subject;
        }

        $snippet = trim(strip_tags((string) ($correspondence->content ?? '')));

        $option = [
            'id' => $correspondence->id,
            'name' => $correspondence->ref_no ? "{$correspondence->subject} ({$correspondence->ref_no})" : $correspondence->subject,
            'title' => $correspondence->subject,
            'subject' => $correspondence->subject,
            'type' => $correspondence->derivedType($viewerPartyId),
            'ref_no' => $correspondence->ref_no,
            'party_ref_no' => $correspondence->party_ref_no,
            'party_ref_date' => $date($correspondence->party_ref_date),
            'ref_date' => $date($correspondence->ref_date),
            'created_at' => $correspondence->created_at?->format('Y-m-d'),
            'party_name' => ($correspondence->derivedType($viewerPartyId) === 'incoming' ? $correspondence->sender?->name : $correspondence->receiver?->name),
            'project_names' => $correspondence->projects->pluck('name')->values()->all(),
            'children_count' => (int) ($correspondence->children_count ?? 0),
            'breadcrumb' => $breadcrumbParts === [] ? null : implode(' ‹ ', array_unique($breadcrumbParts)),
            'content_snippet' => $snippet === '' ? null : mb_substr($snippet, 0, 140),
        ];

        if ($score !== null) {
            $option['score'] = $score;
            $option['reasons'] = $reasons;
        }

        return $option;
    }

    /**
     * Ranked likely parents/children for a correspondence, based on shared
     * projects/parties, ref proximity, date proximity, title
     * similarity, and content mentions. Candidates are scoped to the
     * projects the user can see (unless they hold viewAll).
     *
     * @return array<int, array<string, mixed>>
     */
    private function correspondenceSuggestions(Request $request, Correspondence $target, string $mode, ?int $viewerPartyId = null): array
    {
        $user = $request->user();
        $isParentMode = $mode !== 'child';

        $targetProjectIds = $target->projects->pluck('id')->all();
        $targetPartyIds = array_values(array_filter([$target->from_id, $target->to_id]));

        $excludeIds = [$target->id];

        if ($isParentMode) {
            $excludeIds = [
                ...$excludeIds,
                ...$target->subtreeIds(),
                ...$target->parents->pluck('id')->all(),
            ];
        } else {
            $excludeIds = [
                ...$excludeIds,
                ...$target->subtreeIds(),
                ...$target->ancestorIds(),
                ...$target->children->pluck('id')->all(),
            ];
        }

        $refPrefix = $target->ref_no && mb_strlen($target->ref_no) >= 6
            ? mb_substr($target->ref_no, 0, 6)
            : null;

        $userProjectIds = $user !== null && ! $user->hasPermission('correspondences.viewAll')
            ? $user->projects()->pluck('projects.id')->all()
            : null;

        $candidates = Correspondence::query()
            ->with([
                'sender:id,name',
                'receiver:id,name',
                'creator:id', 'creator.parties:id,name',
                'projects:id,name',
                'parents:id,subject,ref_no',
                'parents.parents:id,subject,ref_no',
            ])
            ->withCount('children')
            ->whereNotIn('id', array_values(array_unique($excludeIds)))
            ->when($userProjectIds !== null, fn ($query) => $query->whereHas(
                'projects',
                fn ($projectQuery) => $projectQuery->whereIn('projects.id', $userProjectIds),
            ))
            ->where(function ($query) use ($targetProjectIds, $targetPartyIds, $refPrefix): void {
                $query->whereHas('projects', fn ($projectQuery) => $projectQuery->whereIn('projects.id', $targetProjectIds))
                    ->orWhereIn('from_id', $targetPartyIds)
                    ->orWhereIn('to_id', $targetPartyIds);

                if ($refPrefix !== null) {
                    $query->orWhere('ref_no', 'like', $refPrefix.'%');
                }
            })
            ->orderByDesc('created_at')
            ->limit(500)
            ->get(['id', 'subject', 'from_id', 'to_id', 'ref_no', 'party_ref_no', 'ref_date', 'party_ref_date', 'created_at', 'content', 'notes']);

        $targetDate = $this->suggestionDate($target);
        $targetTokens = $this->titleTokens($target->subject);
        $targetProjectSet = array_flip($targetProjectIds);

        $scored = [];

        foreach ($candidates as $candidate) {
            $score = 0;
            $reasons = [];

            $sharedProjects = array_filter(
                $candidate->projects->pluck('id')->all(),
                fn (int $id): bool => isset($targetProjectSet[$id]),
            );

            if ($sharedProjects !== []) {
                $score += 30;
                $reasons[] = 'نفس العقد';
            }

            $candidateParties = array_filter([$candidate->from_id, $candidate->to_id]);

            if (array_intersect($candidateParties, $targetPartyIds) !== []) {
                $score += 25;
                $reasons[] = 'نفس الجهة';
            }

            if ($target->ref_no && $candidate->ref_no) {
                $commonPrefix = 0;
                $prefixLimit = min(mb_strlen($target->ref_no), mb_strlen($candidate->ref_no));

                while ($commonPrefix < $prefixLimit && $target->ref_no[$commonPrefix] === $candidate->ref_no[$commonPrefix]) {
                    $commonPrefix++;
                }

                $numericDiff = null;

                if (is_numeric($target->ref_no) && is_numeric($candidate->ref_no)) {
                    $numericDiff = abs((int) $target->ref_no - (int) $candidate->ref_no);
                }

                if ($commonPrefix >= 6 || ($numericDiff !== null && $numericDiff <= 5)) {
                    $score += 20;
                    $reasons[] = 'رقم مرجع متقارب';
                }
            }

            $candidateDate = $this->suggestionDate($candidate);

            if ($targetDate !== null && $candidateDate !== null) {
                $days = abs($targetDate->diffInDays($candidateDate));

                if ($days <= 30) {
                    $score += $days <= 7 ? 15 : 8;
                    $reasons[] = 'تاريخ قريب';
                }

                $directionOk = $isParentMode
                    ? $candidateDate <= $targetDate
                    : $candidateDate >= $targetDate;

                if ($directionOk) {
                    $score += 5;
                }
            }

            $candidateTokens = $this->titleTokens($candidate->subject);
            $tokenUnion = array_unique([...$targetTokens, ...$candidateTokens]);

            if ($tokenUnion !== [] && $targetTokens !== [] && $candidateTokens !== []) {
                $similarity = count(array_intersect($targetTokens, $candidateTokens)) / count($tokenUnion);

                if ($similarity >= 0.5) {
                    $score += 15;
                    $reasons[] = 'عنوان مشابه';
                } elseif ($similarity >= 0.3) {
                    $score += 8;
                    $reasons[] = 'عنوان مشابه';
                }
            }

            $mentioned = false;

            foreach ([$target->ref_no, $target->party_ref_no] as $needle) {
                if ($needle && (str_contains((string) $candidate->content, $needle) || str_contains((string) $candidate->notes, $needle))) {
                    $mentioned = true;
                }
            }

            foreach ([$candidate->ref_no, $candidate->party_ref_no] as $needle) {
                if ($needle && (str_contains((string) $target->content, $needle) || str_contains((string) $target->notes, $needle))) {
                    $mentioned = true;
                }
            }

            if ($mentioned) {
                $score += 20;
                $reasons[] = 'يُذكر في المحتوى';
            }

            if ($score > 0) {
                $scored[] = [
                    'score' => $score,
                    'candidate' => $candidate,
                    'reasons' => array_values(array_unique($reasons)),
                ];
            }
        }

        usort($scored, function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }

            return $b['candidate']->created_at <=> $a['candidate']->created_at;
        });

        return array_map(
            fn (array $entry): array => $this->correspondenceOption($entry['candidate'], $entry['score'], $entry['reasons'], $viewerPartyId),
            array_slice($scored, 0, 8),
        );
    }

    private function suggestionDate(Correspondence $correspondence): ?\DateTimeInterface
    {
        $value = $correspondence->ref_date ?? $correspondence->created_at;

        return $value instanceof \DateTimeInterface ? $value : ($value ? new \DateTime((string) $value) : null);
    }

    /**
     * @return array<int, string>
     */
    private function titleTokens(string $title): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($title)) ?: [];

        return array_values(array_filter($parts, fn (string $part): bool => mb_strlen($part) > 1));
    }

    public function tags(): JsonResponse
    {
        return response()->json([
            'data' => Tag::query()
                ->withCount('correspondences')
                ->orderByDesc('correspondences_count')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Tag $tag) => ['id' => $tag->id, 'name' => $tag->name])
                ->values(),
        ]);
    }

    public function users(): JsonResponse
    {
        return response()->json([
            'data' => User::query()
                ->withCount('followedCorrespondences')
                ->orderByDesc('followed_correspondences_count')
                ->orderBy('name')
                ->get(['id', 'name', 'username'])
                ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'username' => $user->username])
                ->values(),
        ]);
    }

    public function meetingLocations(): JsonResponse
    {
        return response()->json([
            'data' => Meeting::query()
                ->whereNotNull('location')
                ->where('location', '!=', '')
                ->distinct()
                ->orderBy('location')
                ->pluck('location')
                ->values(),
        ]);
    }
}
