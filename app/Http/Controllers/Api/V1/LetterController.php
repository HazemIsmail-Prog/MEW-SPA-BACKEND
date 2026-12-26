<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexLetterRequest;
use App\Http\Requests\Api\V1\StoreLetterRequest;
use App\Http\Requests\Api\V1\UpdateLetterRequest;
use App\Http\Resources\Api\V1\LetterResource;
use App\Models\Letter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class LetterController extends Controller
{
    public function index(IndexLetterRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        $letters = Letter::query()
            ->with('creator')
            ->when(! $request->user()->hasPermission('letters.viewAll'), fn (Builder $query) => $query->where('user_id', $request->user()->id))
            ->when(filled($filters['id'] ?? null), fn (Builder $query) => $query->where('id', $filters['id']))
            ->when(filled($filters['search'] ?? null), fn (Builder $query) => $query->whereAny(
                ['subject', 'body', 'receiver', 'sender', 'copyTo'],
                'LIKE',
                '%'.$filters['search'].'%'
            ))
            ->latest()
            ->paginate($filters['per_page'] ?? 30);

        return LetterResource::collection($letters);
    }

    public function store(StoreLetterRequest $request): JsonResponse
    {
        $this->assertCanChangeAuthor($request);

        $letter = Letter::create($this->withBooleanDefaults($request->validated()));

        return (new LetterResource($letter->load('creator')))->response()->setStatusCode(201);
    }

    public function update(UpdateLetterRequest $request, Letter $letter): LetterResource
    {
        $this->assertCanChangeAuthor($request, $letter->user_id);

        $letter->update($this->withBooleanDefaults($request->validated()));

        return new LetterResource($letter->load('creator'));
    }

    public function duplicate(Request $request, Letter $letter): JsonResponse
    {
        abort_unless($request->user()?->can('duplicate', $letter) ?? false, 403);

        $copy = $letter->replicate();
        $copy->user_id = $request->user()->id;
        $copy->save();

        return (new LetterResource($copy->load('creator')))->response()->setStatusCode(201);
    }

    public function destroy(Request $request, Letter $letter): JsonResponse
    {
        abort_unless($request->user()?->can('delete', $letter) ?? false, 403);

        $letter->delete();

        return response()->json(['message' => 'Letter deleted successfully']);
    }

    /**
     * The letters table declares these flags NOT NULL without defaults, and
     * unchecked form flags are absent from the payload in the old frontend.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function withBooleanDefaults(array $data): array
    {
        foreach (['code', 'internal', 'official', 'has_attachments'] as $flag) {
            $data[$flag] ??= false;
        }

        return $data;
    }

    /**
     * Returns a single letter for the SPA preview page, together with the
     * nearest visible letters before/after it for prev/next navigation.
     */
    public function show(Request $request, Letter $letter): JsonResponse
    {
        abort_unless($request->user()?->can('view', $letter) ?? false, 403);

        [$prevLetterId, $nextLetterId] = $this->adjacentLetterIds($request, $letter);

        $data = (new LetterResource($letter->load('creator')))->toArray($request);

        return response()->json([
            'data' => [...$data, 'prev_letter_id' => $prevLetterId, 'next_letter_id' => $nextLetterId],
        ]);
    }

    /**
     * @return array{0: int|null, 1: int|null} [previous letter id, next letter id]
     */
    private function adjacentLetterIds(Request $request, Letter $letter): array
    {
        $visibleLetters = Letter::query()
            ->when(! $request->user()->hasPermission('letters.viewAll'), fn (Builder $query) => $query->where('user_id', $request->user()->id));

        $prevLetterId = (clone $visibleLetters)->where('id', '<', $letter->id)->max('id');
        $nextLetterId = (clone $visibleLetters)->where('id', '>', $letter->id)->min('id');

        return [
            $prevLetterId !== null ? (int) $prevLetterId : null,
            $nextLetterId !== null ? (int) $nextLetterId : null,
        ];
    }

    private function assertCanChangeAuthor(Request $request, ?int $currentOwnerId = null): void
    {
        $validated = $request->validated();
        $targetUserId = isset($validated['user_id']) && $validated['user_id'] !== null
            ? (int) $validated['user_id']
            : null;

        if ($targetUserId === null || $targetUserId === ($currentOwnerId ?? $request->user()->id)) {
            return;
        }

        abort_unless($request->user()->hasPermission('letters.change-author'), 403);
    }
}
