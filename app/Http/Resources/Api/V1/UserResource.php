<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'project_ids' => $this->relationLoaded('projects')
                ? $this->projects->pluck('id')->values()
                : $this->projects()->pluck('projects.id')->values(),
            'party_id' => $this->party_id,
            'party_ids' => $this->relationLoaded('parties')
                ? $this->parties->pluck('id')->values()
                : $this->parties()->pluck('parties.id')->values(),
            'parties' => $this->whenLoaded('parties', fn () => $this->parties->map(
                fn ($party): array => ['id' => $party->id, 'name' => $party->name]
            )->values()),
            'permissions' => $this->relationLoaded('permissions')
                ? $this->permissions->pluck('name')->values()
                : $this->permissions()->pluck('name')->values(),
            'permission_ids' => $this->relationLoaded('permissions')
                ? $this->permissions->pluck('id')->values()
                : $this->permissions()->pluck('permissions.id')->values(),
            'is_active' => $this->is_active,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
