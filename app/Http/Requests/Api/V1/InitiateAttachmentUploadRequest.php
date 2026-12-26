<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Attachment;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class InitiateAttachmentUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        $correspondence = $this->route('correspondence');

        return $correspondence !== null && ($this->user()?->can('createAttachments', $correspondence) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filename' => [
                'required',
                'string',
                'max:255',
                'regex:/^[^\x00-\x1F\x7F\/\\\\]+$/u',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $name = pathinfo((string) $value, PATHINFO_FILENAME);
                    $extension = strtolower(pathinfo((string) $value, PATHINFO_EXTENSION));

                    if ($name === '' || ! in_array($extension, Attachment::ALLOWED_EXTENSIONS, true)) {
                        $fail('The filename must have an allowed extension.');
                    }
                },
            ],
            'size_bytes' => ['required', 'integer', 'min:1', 'max:'.Attachment::MAX_SIZE_BYTES],
            'description' => ['nullable', 'string', 'max:255'],
            'content_type' => ['nullable', 'string', 'max:255'],
        ];
    }
}
