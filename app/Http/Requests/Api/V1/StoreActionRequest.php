<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Action;
use Illuminate\Foundation\Http\FormRequest;

class StoreActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Action::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date'],
            'authority' => ['nullable', 'string'],
            'description' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'is_milestone' => ['sometimes', 'boolean'],
        ];
    }
}
