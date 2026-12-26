<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VacationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'start_date' => $this->formatted_start_date,
            'formatted_start_date' => $this->formatted_start_date,
            'end_date' => $this->formatted_end_date,
            'formatted_end_date' => $this->formatted_end_date,
            'reason' => $this->reason,
            'type' => $this->type,
            'is_current' => $this->is_current,
            'is_future' => $this->is_future,
            'is_past' => $this->is_past,
            'can_delete' => $this->can_delete,
            'can_update' => $this->can_update,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
