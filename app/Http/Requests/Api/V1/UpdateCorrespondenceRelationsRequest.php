<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ValidatesCorrespondenceRelations;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCorrespondenceRelationsRequest extends FormRequest
{
    use ValidatesCorrespondenceRelations;

    public function authorize(): bool
    {
        $correspondence = $this->route('correspondence');

        return $correspondence !== null && ($this->user()?->can('update', $correspondence) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->relationRules(),
        ];
    }
}
