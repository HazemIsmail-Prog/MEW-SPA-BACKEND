<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class UpdateLetterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $letter = $this->route('letter');

        return $letter !== null && ($this->user()?->can('update', $letter) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'sender' => ['required', 'string'],
            'receiver' => ['required', 'string'],
            'attention_prefix' => ['nullable', 'string', 'max:255'],
            'attention_to' => ['nullable', 'string', 'max:255'],
            'attention_suffix' => ['nullable', 'string', 'max:255'],
            'prefix' => ['required', 'string', 'max:255'],
            'suffix' => ['nullable', 'string', 'max:255'],
            'subject' => ['required', 'string'],
            'copyTo' => ['required', 'string'],
            'body' => ['required', 'string'],
            'address' => ['nullable', 'string'],
            'user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'code' => ['sometimes', 'boolean'],
            'internal' => ['sometimes', 'boolean'],
            'official' => ['sometimes', 'boolean'],
            'has_attachments' => ['sometimes', 'boolean'],
            'preferred_pages' => ['nullable', 'integer', 'min:1', 'max:10'],
        ];
    }
}
