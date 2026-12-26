<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreSnippetRequest;
use App\Http\Requests\Api\V1\UpdateSnippetRequest;
use App\Http\Resources\Api\V1\SnippetResource;
use App\Models\Snippet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SnippetController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        abort_unless($request->user()?->can('viewAny', Snippet::class) ?? false, 403);

        $snippets = Snippet::query()
            ->where(fn ($query) => $query->where('user_id', $request->user()->id)->orWhere('is_global', true))
            ->when(filled($validated['search'] ?? null), fn ($query) => $query->where('content', 'like', '%'.$validated['search'].'%'))
            ->latest('updated_at')
            ->paginate($validated['per_page'] ?? 10);

        return SnippetResource::collection($snippets);
    }

    public function store(StoreSnippetRequest $request): JsonResponse
    {
        $this->assertCanGlobalize($request);

        $snippet = Snippet::create([
            ...$request->validated(),
            'user_id' => $request->user()->id,
        ]);

        return (new SnippetResource($snippet))->response()->setStatusCode(201);
    }

    public function update(UpdateSnippetRequest $request, Snippet $snippet): SnippetResource
    {
        $this->assertCanGlobalize($request);

        $snippet->update($request->validated());

        return new SnippetResource($snippet);
    }

    public function destroy(Request $request, Snippet $snippet): JsonResponse
    {
        abort_unless($request->user()?->can('delete', $snippet) ?? false, 403);

        $snippet->delete();

        return response()->json(['message' => 'Snippet deleted successfully']);
    }

    private function assertCanGlobalize(Request $request): void
    {
        $validated = $request->validated();

        abort_unless(
            ! ($validated['is_global'] ?? false) || $request->user()->hasPermission('snippets.global'),
            403,
        );
    }
}
