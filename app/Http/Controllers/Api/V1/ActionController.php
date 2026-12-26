<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreActionRequest;
use App\Http\Requests\Api\V1\UpdateActionRequest;
use App\Http\Resources\Api\V1\ActionResource;
use App\Models\Action;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ActionController extends Controller
{
    public function index(Project $project): AnonymousResourceCollection
    {
        $actions = $project->actions()
            ->with('creator.projects')
            ->orderBy('date')
            ->get();

        return ActionResource::collection($actions);
    }

    public function store(StoreActionRequest $request, Project $project): JsonResponse
    {
        $validated = $request->validated();
        $validated['is_milestone'] ??= false;

        $action = $project->actions()->create([
            ...$validated,
            'created_by' => $request->user()->id,
        ]);

        return (new ActionResource($action->load('creator.projects')))->response()->setStatusCode(201);
    }

    public function update(UpdateActionRequest $request, Project $project, Action $action): ActionResource
    {
        $validated = $request->validated();
        $validated['is_milestone'] ??= false;

        $action->update($validated);

        return new ActionResource($action->load('creator.projects'));
    }

    public function destroy(Request $request, Project $project, Action $action): JsonResponse
    {
        abort_unless($request->user()?->can('delete', $action) ?? false, 403);

        $action->delete();

        return (new ActionResource($action->load('creator.projects')))->response();
    }
}
