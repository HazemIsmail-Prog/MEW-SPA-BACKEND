<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MeetingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'date' => $this->formatted_date ?? $this->date,
            'formatted_date' => $this->formatted_date,
            'start_time' => $this->formatted_start_time ?? $this->start_time,
            'formatted_start_time' => $this->formatted_start_time,
            'end_time' => $this->formatted_end_time ?? $this->end_time,
            'formatted_end_time' => $this->formatted_end_time,
            'location' => $this->location,
            'attendees' => $this->attendees,
            'notes' => $this->notes,
            'agenda' => $this->agenda,
            'project_ids' => $this->relationLoaded('projects')
                ? $this->projects->pluck('id')->values()
                : $this->projects()->pluck('projects.id')->values(),
            'projects' => $this->whenLoaded('projects', fn () => ProjectResource::collection($this->projects)),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
