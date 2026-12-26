<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class ToggleStepCompletedRequest extends FormRequest
{
    public function authorize(): bool
    {
        $correspondence = $this->route('correspondence');

        return $correspondence !== null && ($this->user()?->can('updateSteps', $correspondence) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'is_completed' => ['required', 'boolean'],
        ];
    }
}
