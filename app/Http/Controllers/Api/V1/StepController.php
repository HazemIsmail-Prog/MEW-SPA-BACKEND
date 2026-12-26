<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ReorderStepsRequest;
use App\Http\Requests\Api\V1\StoreStepRequest;
use App\Http\Requests\Api\V1\ToggleStepCompletedRequest;
use App\Http\Requests\Api\V1\UpdateStepRequest;
use App\Http\Resources\Api\V1\StepResource;
use App\Models\Correspondence;
use App\Models\Step;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class StepController extends Controller
{
    public function index(Request $request, Correspondence $correspondence): AnonymousResourceCollection
    {
        abort_unless($request->user()?->can('viewSteps', $correspondence) ?? false, 403);

        $stepsWithZeroOrders = $correspondence->steps()->where('order', 0)->orderBy('id')->get();

        foreach ($stepsWithZeroOrders as $index => $step) {
            $step->update(['order' => $index + 1]);
        }

        $steps = $correspondence->steps()->orderBy('order')->get();

        return StepResource::collection($steps);
    }

    public function store(StoreStepRequest $request, Correspondence $correspondence): JsonResponse
    {
        $position = ((int) ($correspondence->steps()->max('order') ?? 0)) + 1;

        $step = $correspondence->steps()->create($request->validated());
        $step->update(['order' => $position]);

        return (new StepResource($step))->response()->setStatusCode(201);
    }

    public function update(UpdateStepRequest $request, Correspondence $correspondence, Step $step): StepResource
    {
        $step->update($request->validated());

        return new StepResource($step);
    }

    public function destroy(Request $request, Correspondence $correspondence, Step $step): JsonResponse
    {
        abort_unless($request->user()?->can('deleteSteps', $correspondence) ?? false, 403);

        $order = $step->order;
        $step->delete();

        Step::where('correspondence_id', $correspondence->id)
            ->where('order', '>', $order)
            ->decrement('order');

        return response()->json(['message' => 'Step deleted and reordered successfully']);
    }

    public function toggleCompleted(ToggleStepCompletedRequest $request, Correspondence $correspondence, Step $step): StepResource
    {
        $step->update($request->validated());

        return new StepResource($step);
    }

    public function reorderSteps(ReorderStepsRequest $request, Correspondence $correspondence): JsonResponse
    {
        $validated = $request->validated();

        $step = $correspondence->steps()->findOrFail($validated['id']);
        $currentPosition = $step->order;
        $newPosition = $validated['newPosition'] + 1;

        if ($currentPosition === $newPosition) {
            return response()->json(['message' => 'No reordering necessary']);
        }

        $step->update(['order' => -1]);

        if ($currentPosition < $newPosition) {
            Step::where('correspondence_id', $correspondence->id)
                ->whereBetween('order', [$currentPosition, $newPosition])
                ->where('id', '!=', $step->id)
                ->decrement('order');
        } else {
            Step::where('correspondence_id', $correspondence->id)
                ->whereBetween('order', [$newPosition, $currentPosition])
                ->where('id', '!=', $step->id)
                ->increment('order');
        }

        $step->update(['order' => $newPosition]);

        $steps = Step::where('correspondence_id', $correspondence->id)->orderBy('order')->get();

        foreach ($steps as $index => $orderedStep) {
            $orderedStep->update(['order' => $index + 1]);
        }

        return response()->json(['message' => 'Steps reordered successfully']);
    }
}
