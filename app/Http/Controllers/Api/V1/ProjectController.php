<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreProjectRequest;
use App\Http\Requests\Api\V1\ToggleActiveRequest;
use App\Http\Requests\Api\V1\UpdateProjectRequest;
use App\Http\Resources\Api\V1\ProjectResource;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;

class ProjectController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()?->can('viewAny', Project::class) ?? false, 403);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $projects = Project::query()
            ->when(filled($validated['search'] ?? null), fn ($query) => $query->where('name', 'like', '%'.$validated['search'].'%'))
            ->latest()
            ->paginate($validated['per_page'] ?? 10);

        return ProjectResource::collection($projects);
    }

    public function store(StoreProjectRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $project = Project::create([
            ...Arr::only($validated, ['name']),
            'is_active' => $validated['is_active'] ?? true,
            'created_by' => $request->user()->id,
        ]);

        return (new ProjectResource($project))->response()->setStatusCode(201);
    }

    public function update(UpdateProjectRequest $request, Project $project): ProjectResource
    {
        $project->update(Arr::only($request->validated(), ['name', 'is_active']));

        return new ProjectResource($project);
    }

    public function destroy(Request $request, Project $project): JsonResponse
    {
        abort_unless($request->user()?->can('delete', $project) ?? false, 403);

        $project->delete();

        return response()->json(['message' => 'Project deleted successfully']);
    }

    public function toggleActive(ToggleActiveRequest $request, Project $project): ProjectResource
    {
        abort_unless($request->user()?->can('update', $project) ?? false, 403);

        $project->update(['is_active' => $request->boolean('is_active')]);

        return new ProjectResource($project);
    }
}
