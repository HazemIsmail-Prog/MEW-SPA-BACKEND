<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Meeting;
use Illuminate\Foundation\Http\FormRequest;

class IndexMeetingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Meeting::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
