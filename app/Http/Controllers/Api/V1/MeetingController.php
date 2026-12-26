<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexMeetingRequest;
use App\Http\Requests\Api\V1\StoreMeetingRequest;
use App\Http\Requests\Api\V1\UpdateMeetingRequest;
use App\Http\Resources\Api\V1\MeetingResource;
use App\Models\Meeting;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class MeetingController extends Controller
{
    public function index(IndexMeetingRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        if (filled($validated['month'] ?? null) && filled($validated['year'] ?? null)) {
            $anchor = Carbon::create((int) $validated['year'], (int) $validated['month'], 1);
            $rangeStart = $anchor->copy()->subMonthNoOverflow()->startOfMonth()->toDateString();
            $rangeEnd = $anchor->copy()->addMonthNoOverflow()->endOfMonth()->toDateString();

            $meetings = Meeting::query()
                ->with('projects')
                ->whereBetween('date', [$rangeStart, $rangeEnd])
                ->orderBy('date')
                ->orderBy('start_time')
                ->get();

            return MeetingResource::collection($meetings);
        }

        $meetings = Meeting::query()
            ->with('projects')
            ->orderBy('date')
            ->orderBy('start_time')
            ->paginate($validated['per_page'] ?? 30);

        return MeetingResource::collection($meetings);
    }

    public function store(StoreMeetingRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $meeting = DB::transaction(function () use ($validated): Meeting {
            $meeting = Meeting::create(Arr::except($validated, ['project_ids']));

            if (array_key_exists('project_ids', $validated) && $validated['project_ids'] !== null) {
                $meeting->projects()->sync($validated['project_ids']);
            }

            return $meeting;
        });

        return (new MeetingResource($meeting->load('projects')))->response()->setStatusCode(201);
    }

    public function update(UpdateMeetingRequest $request, Meeting $meeting): MeetingResource
    {
        $validated = $request->validated();

        DB::transaction(function () use ($validated, $meeting): void {
            if (array_key_exists('project_ids', $validated) && $validated['project_ids'] !== null) {
                $meeting->projects()->sync($validated['project_ids']);
            }

            $meeting->update(Arr::except($validated, ['project_ids']));
        });

        return new MeetingResource($meeting->load('projects'));
    }

    public function destroy(Request $request, Meeting $meeting): JsonResponse
    {
        abort_unless($request->user()?->can('delete', $meeting) ?? false, 403);

        DB::transaction(function () use ($meeting): void {
            $meeting->projects()->detach();
            $meeting->delete();
        });

        return response()->json(['message' => 'Meeting deleted successfully']);
    }
}
