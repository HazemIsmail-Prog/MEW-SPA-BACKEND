<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexVacationRequest;
use App\Http\Requests\Api\V1\StoreVacationRequest;
use App\Http\Requests\Api\V1\UpdateVacationRequest;
use App\Http\Resources\Api\V1\VacationResource;
use App\Models\Vacation;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class VacationController extends Controller
{
    public function index(IndexVacationRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        if (filled($validated['month'] ?? null) && filled($validated['year'] ?? null)) {
            $anchor = Carbon::create((int) $validated['year'], (int) $validated['month'], 1);
            $rangeStart = $anchor->copy()->subMonthNoOverflow()->startOfMonth()->toDateString();
            $rangeEnd = $anchor->copy()->addMonthNoOverflow()->endOfMonth()->toDateString();

            $vacations = Vacation::query()
                ->where('start_date', '<=', $rangeEnd)
                ->where('end_date', '>=', $rangeStart)
                ->orderBy('start_date')
                ->get();

            return VacationResource::collection($vacations);
        }

        $vacations = Vacation::query()
            ->orderBy('start_date')
            ->paginate($validated['per_page'] ?? 30);

        return VacationResource::collection($vacations);
    }

    public function store(StoreVacationRequest $request): JsonResponse
    {
        $vacation = Vacation::create($request->validated());

        return (new VacationResource($vacation))->response()->setStatusCode(201);
    }

    public function update(UpdateVacationRequest $request, Vacation $vacation): VacationResource
    {
        $vacation->update($request->validated());

        return new VacationResource($vacation);
    }

    public function destroy(Request $request, Vacation $vacation): JsonResponse
    {
        abort_unless($request->user()?->can('delete', $vacation) ?? false, 403);

        $vacation->delete();

        return response()->json(['message' => 'Vacation deleted successfully']);
    }
}
