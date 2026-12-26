<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexUserRequest;
use App\Http\Requests\Api\V1\StoreUserRequest;
use App\Http\Requests\Api\V1\ToggleActiveRequest;
use App\Http\Requests\Api\V1\UpdateUserRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;

class UserController extends Controller
{
    public function index(IndexUserRequest $request): AnonymousResourceCollection
    {
        $validated = $request->validated();

        $users = User::query()
            ->with(['projects', 'permissions', 'parties'])
            ->when(filled($validated['search'] ?? null), fn ($query) => $query->where('name', 'like', '%'.$validated['search'].'%'))
            ->latest()
            ->paginate($validated['per_page'] ?? 10);

        return UserResource::collection($users);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = User::create(Arr::except($validated, ['project_ids', 'permissions', 'party_ids']));
        $user->projects()->sync($validated['project_ids'] ?? []);
        $user->parties()->sync(collect($validated['party_ids'])
            ->mapWithKeys(fn (int $partyId, int $index): array => [$partyId => ['is_current' => $index === 0]])
            ->all());
        $this->syncPermissions($request, $user, $validated);

        return (new UserResource($user->load(['projects', 'permissions', 'parties'])))->response()->setStatusCode(201);
    }

    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        $validated = $request->validated();

        $data = Arr::except($validated, ['project_ids', 'password', 'permissions', 'party_ids']);

        if (filled($validated['password'] ?? null)) {
            $data['password'] = $validated['password'];
        }

        $user->update($data);

        if (array_key_exists('project_ids', $validated)) {
            $user->projects()->sync($validated['project_ids'] ?? []);
        }

        if (array_key_exists('party_ids', $validated)) {
            $partyIds = $validated['party_ids'] ?? [];
            $activePartyId = in_array($user->party_id, $partyIds, true) ? $user->party_id : ($partyIds[0] ?? null);

            $user->parties()->sync(collect($partyIds)
                ->mapWithKeys(fn (int $partyId): array => [$partyId => ['is_current' => $partyId === $activePartyId]])
                ->all());
        }
        $this->syncPermissions($request, $user, $validated);

        return new UserResource($user->load(['projects', 'permissions', 'parties']));
    }

    public function updateProjects(Request $request, User $user): UserResource
    {
        abort_unless($request->user()?->can('update', $user) ?? false, 403);

        $validated = $request->validate([
            'project_ids' => ['required', 'array'],
            'project_ids.*' => ['integer', 'exists:projects,id'],
        ]);

        $user->projects()->sync($validated['project_ids']);

        return new UserResource($user->load(['projects', 'permissions', 'parties']));
    }

    public function updatePermissions(Request $request, User $user): UserResource
    {
        abort_unless($request->user()?->hasPermission('users.permissions') ?? false, 403);

        $validated = $request->validate([
            'permissions' => ['required', 'array'],
            'permissions.*' => ['integer', 'exists:permissions,id'],
        ]);

        $user->permissions()->sync($validated['permissions']);

        return new UserResource($user->load(['projects', 'permissions', 'parties']));
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        abort_unless($request->user()?->can('delete', $user) ?? false, 403);

        $user->delete();

        return response()->json(['message' => 'User deleted successfully']);
    }

    public function toggleActive(ToggleActiveRequest $request, User $user): UserResource
    {
        abort_unless($request->user()?->can('update', $user) ?? false, 403);

        $user->update(['is_active' => $request->boolean('is_active')]);

        return new UserResource($user->load(['projects', 'permissions', 'parties']));
    }

    /**
     * Sync the target user's permissions when the payload carries them.
     * Changing permissions requires the dedicated permission to grant it.
     *
     * @param  array<string, mixed>  $validated
     */
    private function syncPermissions(Request $request, User $user, array $validated): void
    {
        if (! array_key_exists('permissions', $validated)) {
            return;
        }

        abort_unless($request->user()?->hasPermission('users.permissions') ?? false, 403);

        $user->permissions()->sync($validated['permissions'] ?? []);
    }
}
