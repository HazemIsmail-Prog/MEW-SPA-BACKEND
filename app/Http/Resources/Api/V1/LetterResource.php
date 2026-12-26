<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LetterResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $showCreator = $request->user() === null || $request->user()->hasPermission('letters.viewAll');

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'subject' => $this->subject,
            'sender' => $this->sender,
            'prefix' => $this->prefix,
            'suffix' => $this->suffix,
            'receiver' => $this->receiver,
            'attention_prefix' => $this->attention_prefix,
            'attention_to' => $this->attention_to,
            'attention_suffix' => $this->attention_suffix,
            ...($showCreator ? [
                'creator' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            ] : []),
            'body' => $this->body,
            'official' => $this->official,
            'internal' => $this->internal,
            'code' => $this->code,
            'has_attachments' => $this->has_attachments,
            'preferred_pages' => $this->preferred_pages,
            'address' => $this->address,
            'copyTo' => $this->copyTo,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
