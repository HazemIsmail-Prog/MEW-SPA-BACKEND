<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\Correspondence;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Shared validation for the hierarchy (parents/children) and loose
 * accepted by the correspondence store/update payloads.
 *
 * `parent_ids` / `child_ids` may be absent (edges untouched), null or []
 * (detach all). Cycle checks run against the *proposed* graph — existing
 * edges incident to the correspondence are replaced by the payload's —
 * so payloads carrying both sides are judged as a whole.
 */
trait ValidatesCorrespondenceRelations
{
    /**
     * @var array<int, array<int, int>>|null
     */
    private ?array $proposedChildrenByParent = null;

    /**
     * @var array<int, int>|null
     */
    private ?array $userProjectIds = null;

    /**
     * @return array<string, mixed>
     */
    private function relationRules(): array
    {
        return [
            'parent_ids' => ['nullable', 'array'],
            'parent_ids.*' => [
                'distinct',
                'integer',
                Rule::exists('correspondences', 'id'),
                $this->notSelfRule('Cannot link a correspondence to itself.'),
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($this->proposedGraphHasCycleThroughCorrespondence()) {
                        $fail('Linking this parent would create a cycle.');
                    }
                },
                $this->visibleRule(),
            ],
            'child_ids' => ['nullable', 'array'],
            'child_ids.*' => [
                'distinct',
                'integer',
                Rule::exists('correspondences', 'id'),
                $this->notSelfRule('Cannot link a correspondence to itself.'),
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($this->proposedGraphHasCycleThroughCorrespondence()) {
                        $fail('Linking this child would create a cycle.');
                    }
                },
                $this->visibleRule(),
            ],
        ];
    }

    private function routedCorrespondence(): ?Correspondence
    {
        $correspondence = $this->route('correspondence');

        return $correspondence instanceof Correspondence ? $correspondence : null;
    }

    private function notSelfRule(string $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($message): void {
            $correspondence = $this->routedCorrespondence();

            if ($correspondence !== null && (int) $value === $correspondence->id) {
                $fail($message);
            }
        };
    }

    private function visibleRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! $this->isVisibleToUser((int) $value)) {
                $fail('The selected correspondence is not available.');
            }
        };
    }

    private function isVisibleToUser(int $correspondenceId): bool
    {
        $user = $this->user();

        if ($user === null || $user->hasPermission('correspondences.viewAll')) {
            return true;
        }

        $this->userProjectIds ??= $user->projects()->pluck('projects.id')->map(fn ($id): int => (int) $id)->all();

        return Correspondence::query()
            ->whereKey($correspondenceId)
            ->whereHas('projects', fn ($query) => $query->whereIn('projects.id', $this->userProjectIds))
            ->exists();
    }

    /**
     * Ids from the payload for a field, or null when the key is absent
     * (meaning "leave unchanged" on update). Null/empty means detach all.
     *
     * @return array<int, int>|null
     */
    private function payloadIds(string $field): ?array
    {
        $input = $this->input();

        if (! is_array($input) || ! array_key_exists($field, $input)) {
            return null;
        }

        if (! is_array($input[$field]) && $input[$field] !== null) {
            return [];
        }

        return array_map('intval', $input[$field] ?? []);
    }

    /**
     * Adjacency (parent id => child ids) of the graph as it would look
     * after applying this payload: edges incident to the routed
     * correspondence are replaced by its proposed parents/children.
     *
     * @return array<int, array<int, int>>
     */
    private function proposedChildrenByParent(): array
    {
        if ($this->proposedChildrenByParent !== null) {
            return $this->proposedChildrenByParent;
        }

        $childrenByParent = [];

        foreach (DB::table('correspondence_relations')->get(['parent_id', 'child_id']) as $row) {
            $childrenByParent[(int) $row->parent_id][] = (int) $row->child_id;
        }

        $correspondence = $this->routedCorrespondence();
        $parentIds = $this->payloadIds('parent_ids') ?? [];
        $childIds = $this->payloadIds('child_ids') ?? [];

        if ($correspondence !== null) {
            // Drop every existing edge incident to this correspondence;
            // the proposed sets below re-add the ones the payload keeps.
            foreach ($childrenByParent as $parentId => $siblings) {
                $childrenByParent[$parentId] = array_values(array_filter(
                    $siblings,
                    fn (int $childId): bool => $childId !== $correspondence->id,
                ));
            }

            unset($childrenByParent[$correspondence->id]);

            $keptParentIds = array_key_exists('parent_ids', (array) $this->input())
                ? $parentIds
                : $this->currentParentIds($correspondence);
            $keptChildIds = array_key_exists('child_ids', (array) $this->input())
                ? $childIds
                : $this->currentChildIds($correspondence);

            foreach ($keptParentIds as $parentId) {
                $childrenByParent[$parentId][] = $correspondence->id;
            }

            $childrenByParent[$correspondence->id] = array_values($keptChildIds);
        } else {
            // Not-yet-created correspondence: represent it with the
            // sentinel id 0, which no real row can have.
            foreach ($parentIds as $parentId) {
                $childrenByParent[$parentId][] = 0;
            }

            $childrenByParent[0] = array_values($childIds);
        }

        return $this->proposedChildrenByParent = $childrenByParent;
    }

    /**
     * @return array<int, int>
     */
    private function currentParentIds(Correspondence $correspondence): array
    {
        return DB::table('correspondence_relations')
            ->where('child_id', $correspondence->id)
            ->pluck('parent_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @return array<int, int>
     */
    private function currentChildIds(Correspondence $correspondence): array
    {
        return DB::table('correspondence_relations')
            ->where('parent_id', $correspondence->id)
            ->pluck('child_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Whether the proposed graph contains a cycle through the routed
     * correspondence (or through the sentinel node for a new one): a
     * directed walk starting there must be able to return to it.
     */
    private function proposedGraphHasCycleThroughCorrespondence(): bool
    {
        $graph = $this->proposedChildrenByParent();
        $startId = $this->routedCorrespondence()?->id ?? 0;

        $seen = [];
        $queue = $graph[$startId] ?? [];

        while ($queue !== []) {
            $currentId = array_shift($queue);

            if ($currentId === $startId) {
                return true;
            }

            if (isset($seen[$currentId])) {
                continue;
            }

            $seen[$currentId] = true;

            foreach ($graph[$currentId] ?? [] as $nextId) {
                $queue[] = $nextId;
            }
        }

        return false;
    }
}
