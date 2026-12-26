<?php

namespace App\Jobs;

use App\Models\Attachment;
use App\Services\S3MultipartService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Runs after the per-part upload batch finishes: assembles the S3
 * multipart upload from the uploaded parts, checks the real size,
 * cleans the staged temp chunks, and dispatches verification.
 */
class CompleteMultipartUploadJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public int $attachmentId, public ?int $partSize = null) {}

    public function handle(S3MultipartService $uploads): void
    {
        $attachment = Attachment::find($this->attachmentId);

        if ($attachment === null
            || $attachment->verified_at !== null
            || $attachment->failure_reason !== null
            || $attachment->handoff_completed_at === null
            || ! $attachment->s3_upload_id) {
            return;
        }

        try {
            $uploaded = $uploads->uploadedParts($attachment->file, (string) $attachment->s3_upload_id);
        } catch (Throwable $exception) {
            if ($this->headMatches($uploads, $attachment)) {
                $this->finishAsProcessing($uploads, $attachment);

                return;
            }

            throw $exception;
        }

        $sizeBytes = (int) $attachment->size_bytes;
        $expectedParts = $this->partSize !== null && $this->partSize > 0
            ? (int) ceil($sizeBytes / $this->partSize)
            : $uploads->planParts($sizeBytes)['parts_count'];
        $parts = $uploaded['parts'];

        if ($expectedParts < 1 || array_keys($parts) !== range(1, $expectedParts)) {
            throw new RuntimeException('Uploaded parts are incomplete for attachment '.$attachment->id);
        }

        // Never complete a multipart upload unless the uploaded parts add up
        // to the declared size; completing early leaves a smaller object.
        $sizes = $uploaded['sizes'] ?? null;
        if (is_array($sizes) && array_sum($sizes) !== $sizeBytes) {
            throw new RuntimeException('Uploaded part sizes do not match the declared size for attachment '.$attachment->id);
        }

        $completeParts = [];
        foreach ($parts as $partNumber => $etag) {
            $completeParts[] = ['part_number' => $partNumber, 'etag' => $etag];
        }

        $uploads->completeUpload($attachment->file, (string) $attachment->s3_upload_id, $completeParts);
        $this->finishAsProcessing($uploads, $attachment);
    }

    private function headMatches(S3MultipartService $uploads, Attachment $attachment): bool
    {
        $head = $uploads->head($attachment->file);

        return $head['size'] !== null && $head['size'] === (int) $attachment->size_bytes;
    }

    private function finishAsProcessing(S3MultipartService $uploads, Attachment $attachment): void
    {
        $head = $uploads->head($attachment->file);

        if ($head['size'] === null || $head['size'] !== (int) $attachment->size_bytes) {
            Storage::disk(Attachment::disk())->delete($attachment->file);
            $attachment->update([
                's3_upload_id' => null,
                'failure_reason' => 'Uploaded size does not match the declared size.',
            ]);
            $this->deleteTempFiles($attachment);

            return;
        }

        $attachment->update([
            's3_upload_id' => null,
            'upload_progress' => 100,
            'mime_type' => $head['content_type'] ?? $attachment->mime_type,
        ]);

        $this->deleteTempFiles($attachment);

        VerifyAttachmentJob::dispatch($attachment->fresh());
    }

    private function deleteTempFiles(Attachment $attachment): void
    {
        Storage::disk('local')->deleteDirectory('attachment-uploads/'.$attachment->id);
    }
}
