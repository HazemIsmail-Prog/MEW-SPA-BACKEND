<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Correspondence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class CorrespondenceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $uncompletedCount = $this->relationLoaded('uncompletedSteps')
            ? $this->uncompletedSteps->count()
            : $this->uncompletedSteps()->count();

        $completedCount = $this->relationLoaded('steps')
            ? $this->steps->where('is_completed', true)->count()
            : $this->steps()->where('is_completed', true)->count();

        $children = $this->childItems(
            $this->relationLoaded('children') ? $this->children : $this->children()->get()
        );
        $subtreePending = $this->subtreeStepsProgress()['pending'];

        return [
            'id' => $this->id,
            'project_ids' => $this->relationLoaded('projects')
                ? $this->projects->pluck('id')->values()
                : $this->projects()->pluck('projects.id')->values(),
            'parent_ids' => $this->parentIdsFor($this->resource),
            'parents' => $this->whenLoaded('parents', fn () => $this->parents->map(
                fn (Correspondence $parent): array => $this->parentItem($parent)
            )->values()),
            'ancestor_ids' => $this->ancestorIdsFor($this->resource),
            'children' => $children,
            'children_count' => count($children),
            'attachments_count' => $this->attachments_count ?? $this->attachments()->count(),
            'incomplete_attachments_count' => (int) ($this->incomplete_attachments_count ?? $this->attachments()->whereNull('verified_at')->count()),
            'from_id' => $this->from_id,
            'to_id' => $this->to_id,
            'sender' => $this->whenLoaded('sender', fn () => $this->sender !== null ? ['id' => $this->sender->id, 'name' => $this->sender->name] : null),
            'receiver' => $this->whenLoaded('receiver', fn () => $this->receiver !== null ? ['id' => $this->receiver->id, 'name' => $this->receiver->name] : null),
            'type' => $this->derivedType($this->viewerPartyId($request)),
            'alert_after' => $this->alert_after,
            'alertable' => $this->created_at !== null
                && $this->alert_after > 0
                && $this->created_at->startOfDay()->diffInDays(now()->startOfDay()) >= $this->alert_after
                && $subtreePending > 0,
            'subject' => $this->subject,
            'title' => $this->subject,
            'ref_no' => $this->ref_no,
            'party_ref_no' => $this->party_ref_no,
            'content' => $this->content,
            'notes' => $this->notes,
            'ref_date' => $this->ref_date?->format('Y-m-d'),
            'party_ref_date' => $this->party_ref_date?->format('Y-m-d'),
            'follow_ids' => $this->relationLoaded('users')
                ? $this->users->pluck('id')->values()
                : $this->users()->pluck('users.id')->values(),
            'tag_ids' => $this->relationLoaded('tags')
                ? $this->tags->pluck('id')->values()
                : $this->tags()->pluck('tags.id')->values(),
            'completed_steps_count' => $completedCount,
            'pending_steps_count' => $uncompletedCount,
            'steps_total_count' => $completedCount + $uncompletedCount,
            'steps_progress' => $this->subtreeStepsProgress(),
            'uncompleted_steps' => $this->whenLoaded('uncompletedSteps', fn () => StepResource::collection(
                $this->uncompletedSteps->sortBy('order')->values()
            )),
            'creator' => $this->whenLoaded('creator', fn () => $this->creator !== null ? ['id' => $this->creator->id, 'name' => $this->creator->name] : null),
            'can_delete' => $user !== null && $user->can('delete', $this->resource),
            'can_update' => $user !== null && $user->can('update', $this->resource),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function viewerPartyId(Request $request): ?int
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        $user->loadMissing('parties');

        return $user->party_id;
    }

    /**
     * @return array<int, int>
     */
    private function parentIdsFor(Correspondence $correspondence): array
    {
        $precomputed = $correspondence->getAttribute('parent_ids');

        if (is_array($precomputed)) {
            return array_map('intval', array_values($precomputed));
        }

        if ($correspondence->relationLoaded('parents')) {
            return $correspondence->parents->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
        }

        return $correspondence->parents()->pluck('correspondences.id')->map(fn ($id): int => (int) $id)->values()->all();
    }

    /**
     * @return array<int, int>
     */
    private function ancestorIdsFor(Correspondence $correspondence): array
    {
        $precomputed = $correspondence->getAttribute('ancestor_ids');

        if (is_array($precomputed)) {
            return array_map('intval', array_values($precomputed));
        }

        return $correspondence->ancestorIds();
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryItem(Correspondence $correspondence): array
    {
        return [
            'id' => $correspondence->id,
            'title' => $correspondence->subject,
            'type' => $correspondence->type,
            'ref_no' => $correspondence->ref_no,
            'ref_date' => $correspondence->ref_date?->format('Y-m-d'),
        ];
    }

    /**
     * Rich parent payload (same shape as a child item) when the parent's
     * card relations are loaded — used by the details page to render each
     * parent like an index card. Falls back to the thin summary otherwise,
     * so list responses don't trigger per-correspondence parent queries.
     *
     * @return array<string, mixed>
     */
    private function parentItem(Correspondence $correspondence): array
    {
        if ($correspondence->relationLoaded('projects')
            && $correspondence->relationLoaded('users')
            && $correspondence->relationLoaded('steps')
            && $correspondence->relationLoaded('uncompletedSteps')
            && $correspondence->relationLoaded('sender')
            && $correspondence->relationLoaded('receiver')) {
            return $this->childItems([$correspondence])[0];
        }

        return $this->summaryItem($correspondence);
    }

    /**
     * Completed/pending/total step counts across this correspondence and every
     * descendant at all levels (single recursive query).
     *
     * @return array{completed: int, pending: int, total: int}
     */
    private function subtreeStepsProgress(): array
    {
        $precomputed = $this->getAttribute('steps_progress');

        if (is_array($precomputed)) {
            return $precomputed;
        }

        return $this->subtreeStepsProgressFor($this->id);
    }

    /**
     * @return array{completed: int, pending: int, total: int}
     */
    private function subtreeStepsProgressFor(int $correspondenceId): array
    {
        $row = DB::selectOne(
            <<<'SQL'
                WITH RECURSIVE subtree(id) AS (
                    SELECT id FROM correspondences WHERE id = ?
                    UNION
                    SELECT r.child_id FROM correspondence_relations r
                    INNER JOIN subtree s ON r.parent_id = s.id
                )
                SELECT COUNT(*) AS total,
                       COALESCE(SUM(CASE WHEN steps.is_completed THEN 1 ELSE 0 END), 0) AS completed
                FROM steps
                WHERE steps.correspondence_id IN (SELECT id FROM subtree)
                SQL,
            [$correspondenceId],
        );

        $total = (int) ($row->total ?? 0);
        $completed = (int) ($row->completed ?? 0);

        return [
            'completed' => $completed,
            'pending' => $total - $completed,
            'total' => $total,
        ];
    }

    /**
     * @param  iterable<Correspondence>  $correspondences
     * @return array<int, array<string, mixed>>
     */
    private function childItems(iterable $correspondences): array
    {
        $items = [];

        foreach ($correspondences as $child) {
            $childCompleted = $child->relationLoaded('steps')
                ? $child->steps->where('is_completed', true)->count()
                : $child->steps()->where('is_completed', true)->count();
            $childPending = $child->relationLoaded('uncompletedSteps')
                ? $child->uncompletedSteps->count()
                : $child->uncompletedSteps()->count();
            $childProgress = $this->subtreeStepsProgressFor($child->id);
            $childAlertable = $child->created_at !== null
                && $child->alert_after > 0
                && $child->created_at->copy()->startOfDay()->diffInDays(now()->startOfDay()) >= $child->alert_after
                && $childProgress['pending'] > 0;

            $items[] = [
                'id' => $child->id,
                'title' => $child->subject,
                'ref_no' => $child->ref_no,
                'type' => $child->type,
                'ref_date' => $child->ref_date?->format('Y-m-d'),
                'parent_ids' => $this->parentIdsFor($child),
                'projects' => $child->relationLoaded('projects')
                    ? $child->projects->map(fn ($project): array => ['id' => $project->id, 'name' => $project->name])->values()
                    : $child->projects()->select('projects.id', 'projects.name')->get()->map(fn ($project): array => ['id' => $project->id, 'name' => $project->name])->values(),
                'from_id' => $child->from_id,
                'to_id' => $child->to_id,
                'party_ref_no' => $child->party_ref_no,
                'party_ref_date' => $child->party_ref_date?->format('Y-m-d'),
                'followers' => $child->relationLoaded('users')
                    ? $child->users->map(fn ($user): array => ['id' => $user->id, 'name' => $user->name])->values()
                    : $child->users()->select('users.id', 'users.name')->get()->map(fn ($user): array => ['id' => $user->id, 'name' => $user->name])->values(),
                'incomplete_attachments_count' => (int) ($child->getAttribute('incomplete_attachments_count') ?? $child->attachments()->whereNull('verified_at')->count()),
                'alertable' => $childAlertable,
                'completed_steps_count' => $childCompleted,
                'pending_steps_count' => $childPending,
                'steps_progress' => $childProgress,
                'uncompleted_steps' => $child->relationLoaded('uncompletedSteps')
                    ? StepResource::collection($child->uncompletedSteps->sortBy('order')->values())
                    : StepResource::collection($child->uncompletedSteps()->orderBy('order')->get()),
                'sender' => $child->relationLoaded('sender') && $child->sender !== null
                    ? ['id' => $child->sender->id, 'name' => $child->sender->name]
                    : null,
                'receiver' => $child->relationLoaded('receiver') && $child->receiver !== null
                    ? ['id' => $child->receiver->id, 'name' => $child->receiver->name]
                    : null,
            ];
        }

        return $items;
    }
}
