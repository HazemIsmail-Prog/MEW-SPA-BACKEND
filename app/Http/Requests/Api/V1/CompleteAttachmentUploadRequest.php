<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class CompleteAttachmentUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        $correspondence = $this->route('correspondence');

        return $correspondence !== null && ($this->user()?->can('createAttachments', $correspondence) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'parts' => ['required', 'array', 'min:1', 'max:10000'],
            'parts.*.part_number' => ['required', 'integer', 'min:1', 'max:10000'],
            'parts.*.etag' => ['required', 'string', 'max:260'],
        ];
    }
}
