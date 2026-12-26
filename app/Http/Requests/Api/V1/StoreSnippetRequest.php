<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Snippet;
use Illuminate\Foundation\Http\FormRequest;

class StoreSnippetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Snippet::class) ?? false;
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
