<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StorePartyRequest;
use App\Http\Requests\Api\V1\ToggleActiveRequest;
use App\Http\Requests\Api\V1\UpdatePartyRequest;
use App\Http\Resources\Api\V1\PartyResource;
use App\Models\Party;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PartyController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()?->can('viewAny', Party::class) ?? false, 403);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $parties = Party::query()
            ->when(filled($validated['search'] ?? null), fn ($query) => $query->where('name', 'like', '%'.$validated['search'].'%'))
            ->latest()
            ->paginate($validated['per_page'] ?? 10);

        return PartyResource::collection($parties);
    }

    public function store(StorePartyRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $party = Party::create([
            'name' => $validated['name'],
            'is_active' => $validated['is_active'] ?? true,
            'created_by' => $request->user()->id,
            'letters' => $validated['letters'] ?? null,
        ]);

        return (new PartyResource($party))->response()->setStatusCode(201);
    }

    public function update(UpdatePartyRequest $request, Party $party): PartyResource
    {
        $party->update($request->validated());

        return new PartyResource($party);
    }

    public function destroy(Request $request, Party $party): JsonResponse
    {
        abort_unless($request->user()?->can('delete', $party) ?? false, 403);

        $party->delete();

        return response()->json(['message' => 'Party deleted successfully']);
    }

    public function toggleActive(ToggleActiveRequest $request, Party $party): PartyResource
    {
        abort_unless($request->user()?->can('update', $party) ?? false, 403);

        $party->update(['is_active' => $request->boolean('is_active')]);

        return new PartyResource($party);
    }
}
