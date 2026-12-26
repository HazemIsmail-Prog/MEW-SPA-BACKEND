<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreTagRequest;
use App\Http\Requests\Api\V1\ToggleActiveRequest;
use App\Http\Requests\Api\V1\UpdateTagRequest;
use App\Http\Resources\Api\V1\TagResource;
use App\Models\Tag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TagController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()?->can('viewAny', Tag::class) ?? false, 403);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $tags = Tag::query()
            ->when(filled($validated['search'] ?? null), fn ($query) => $query->where('name', 'like', '%'.$validated['search'].'%'))
            ->latest()
            ->paginate($validated['per_page'] ?? 10);

        return TagResource::collection($tags);
    }

    public function store(StoreTagRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $tag = Tag::create([
            'name' => $validated['name'],
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return (new TagResource($tag))->response()->setStatusCode(201);
    }

    public function update(UpdateTagRequest $request, Tag $tag): TagResource
    {
        $tag->update($request->validated());

        return new TagResource($tag);
    }

    public function destroy(Request $request, Tag $tag): JsonResponse
    {
        abort_unless($request->user()?->can('delete', $tag) ?? false, 403);

        $tag->delete();

        return response()->json(['message' => 'Tag deleted successfully']);
    }

    public function toggleActive(ToggleActiveRequest $request, Tag $tag): TagResource
    {
        abort_unless($request->user()?->can('update', $tag) ?? false, 403);

        $tag->update(['is_active' => $request->boolean('is_active')]);

        return new TagResource($tag);
    }
}
