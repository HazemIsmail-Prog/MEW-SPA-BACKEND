<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Correspondence;
use Illuminate\Foundation\Http\FormRequest;

class IndexCorrespondenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Correspondence::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'project_ids' => ['nullable', 'array'],
            'project_ids.*' => ['integer', 'exists:projects,id'],
            'party_ids' => ['nullable', 'array'],
            'party_ids.*' => ['integer', 'exists:parties,id'],
            'follower_ids' => ['nullable', 'array'],
            'follower_ids.*' => ['integer', 'exists:users,id'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['integer', 'exists:tags,id'],
            'types' => ['nullable', 'array'],
            'types.*' => ['string', 'in:incoming,outgoing'],
            'statuses' => ['nullable', 'array'],
            'statuses.*' => ['string', 'in:completed,pending'],
            'roots_only' => ['nullable', 'boolean'],
            'parent_id' => ['nullable', 'integer', 'exists:correspondences,id'],
            'has_children' => ['nullable', 'boolean'],
            'orderBy' => ['nullable', 'string', 'in:created_at,updated_at'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
