<?php

namespace Database\Factories;

use App\Models\Attachment;
use App\Models\Correspondence;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Attachment>
 */
class AttachmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'correspondence_id' => Correspondence::factory(),
            'description' => fake()->words(2, true),
            'file' => 'Attachments/'.fake()->uuid().'.pdf',
            'original_name' => 'document.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 12345,
            'upload_progress' => 100,
            'handoff_completed_at' => now(),
            'verified_at' => now(),
        ];
    }

    public function uploading(): static
    {
        return $this->state(fn (array $attributes): array => [
            'verified_at' => null,
            'handoff_completed_at' => null,
            'failure_reason' => null,
            'upload_progress' => 0,
            's3_upload_id' => 'test-upload-id',
        ]);
    }

    public function processing(): static
    {
        return $this->state(fn (array $attributes): array => [
            'verified_at' => null,
            'handoff_completed_at' => now(),
            'failure_reason' => null,
        ]);
    }
}
