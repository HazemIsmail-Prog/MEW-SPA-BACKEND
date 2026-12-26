<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreInfoRequest;
use App\Http\Requests\Api\V1\UpdateInfoRequest;
use App\Http\Resources\Api\V1\InfoResource;
use App\Models\Info;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InfoController extends Controller
{
    public function index(Project $project): AnonymousResourceCollection
    {
        $infos = $project->infos()->orderBy('index')->get();

        return InfoResource::collection($infos);
    }

    public function store(StoreInfoRequest $request, Project $project): JsonResponse
    {
        $validated = $request->validated();

        $info = $project->infos()->create([
            'key' => $validated['key'],
            'value' => $validated['value'],
            'index' => ((float) ($project->infos()->max('index') ?? 0)) + 1,
        ]);

        return (new InfoResource($info))->response()->setStatusCode(201);
    }

    public function update(UpdateInfoRequest $request, Project $project, Info $info): InfoResource
    {
        $info->update($request->validated());

        return new InfoResource($info);
    }

    public function destroy(Request $request, Project $project, Info $info): JsonResponse
    {
        abort_unless($request->user()?->can('delete', $info) ?? false, 403);

        $info->delete();

        return (new InfoResource($info))->response();
    }
}
