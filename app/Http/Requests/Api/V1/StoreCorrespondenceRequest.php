<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ValidatesCorrespondenceRelations;
use App\Models\Correspondence;
use Illuminate\Foundation\Http\FormRequest;

class StoreCorrespondenceRequest extends FormRequest
{
    use ValidatesCorrespondenceRelations;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Correspondence::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'project_ids' => ['required', 'array', 'min:1'],
            'project_ids.*' => ['integer', 'exists:projects,id'],
            'from_id' => [$this->input('type') === 'incoming' ? 'required' : 'nullable', 'integer', 'exists:parties,id'],
            'to_id' => [$this->input('type') === 'outgoing' ? 'required' : 'nullable', 'integer', 'exists:parties,id'],
            'type' => ['required', 'string', 'in:incoming,outgoing'],
            'alert_after' => ['nullable', 'integer', 'min:0'],
            'subject' => ['required', 'string'],
            'ref_no' => ['nullable', 'string', 'max:255'],
            'party_ref_no' => ['nullable', 'string', 'max:255'],
            'content' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'ref_date' => ['nullable', 'date'],
            'party_ref_date' => ['nullable', 'date'],
            'follow_ids' => ['nullable', 'array'],
            'follow_ids.*' => ['integer', 'exists:users,id'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['integer', 'exists:tags,id'],
            ...$this->relationRules(),
        ];
    }
}
