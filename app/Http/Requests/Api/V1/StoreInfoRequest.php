<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Info;
use Illuminate\Foundation\Http\FormRequest;

class StoreInfoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Info::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'key' => ['required', 'string'],
            'value' => ['required', 'string'],
        ];
    }
}
