<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSnippetRequest extends FormRequest
{
    public function authorize(): bool
    {
        $snippet = $this->route('snippet');

        return $snippet !== null && ($this->user()?->can('update', $snippet) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'content' => ['required', 'string', 'max:5000'],
            'is_global' => ['sometimes', 'boolean'],
        ];
    }
}
