<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ActionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'created_by' => $this->created_by,
            'creator' => $this->whenLoaded('creator', fn () => $this->creator !== null ? new UserResource($this->creator) : null),
            'date' => $this->date,
            'authority' => $this->authority,
            'description' => $this->description,
            'notes' => $this->notes,
            'is_milestone' => $this->is_milestone,
            'can_delete' => $this->can_delete,
            'can_edit' => $this->can_edit,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
