<?php

namespace App\Jobs;

use App\Models\Attachment;
use App\Services\S3MultipartService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Upload job created at initiate time. If the browser goes away
 * mid-transfer (closed tab, refresh, lost connection) the `complete`
 * call never happens, so no verification job would be dispatched and
 * the parts already in S3 would stall forever. When this job runs it
 * inspects the uploaded parts server-side:
 *
 * - Every expected part is present: the browser finished transferring
 *   but died before completing, so the job completes the multipart
 *   upload itself and dispatches the verification job.
 * - Parts are missing and none completed recently: the upload was
 *   abandoned, so abort the multipart upload and delete the row.
 * - Parts are still arriving (genuinely long upload): re-check later.
 */
class AbandonStaleUploadJob implements ShouldQueue
{
    use Queueable;

    public const DELAY_MINUTES = 15;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $attachmentId) {}

    public function handle(S3MultipartService $uploads): void
    {
        $attachment = Attachment::find($this->attachmentId);

        if ($attachment === null || in_array($attachment->derivedStatus(), [Attachment::STATUS_READY, Attachment::STATUS_FAILED], true)) {
            return;
        }

        if (! $attachment->s3_upload_id) {
            $this->abandonIfStale($uploads, $attachment, $attachment->updated_at);

            return;
        }

        try {
            $uploaded = $uploads->uploadedParts($attachment->file, (string) $attachment->s3_upload_id);
        } catch (Throwable $exception) {
            Log::warning('Upload watchdog could not list parts: '.$exception->getMessage(), [
                'attachment_id' => $attachment->id,
            ]);
            $this->reschedule();

            return;
        }

        $expectedParts = $uploads->planParts((int) $attachment->size_bytes)['parts_count'];
        $parts = $uploaded['parts'];

        if ($expectedParts > 0 && array_keys($parts) === range(1, $expectedParts)) {
            $this->finishUpload($uploads, $attachment, $parts);

            return;
        }

        $activityTimestamp = max($uploaded['last_activity_at'] ?? 0, $attachment->updated_at->timestamp);
        $activityAt = Carbon::createFromTimestamp($activityTimestamp);

        $this->abandonIfStale($uploads, $attachment, $activityAt);
    }

    /**
     * @param  array<int, string>  $parts
     */
    private function finishUpload(S3MultipartService $uploads, Attachment $attachment, array $parts): void
    {
        $completeParts = [];
        foreach ($parts as $partNumber => $etag) {
            $completeParts[] = ['part_number' => $partNumber, 'etag' => $etag];
        }

        try {
            $uploads->completeUpload($attachment->file, (string) $attachment->s3_upload_id, $completeParts);
        } catch (Throwable $exception) {
            Log::warning('Upload watchdog failed to complete multipart upload: '.$exception->getMessage(), [
                'attachment_id' => $attachment->id,
            ]);
            $this->reschedule();

            return;
        }

        $head = $uploads->head($attachment->file);

        if ($head['size'] === null || $head['size'] !== (int) $attachment->size_bytes) {
            Storage::disk(Attachment::disk())->delete($attachment->file);
            $attachment->update([
                's3_upload_id' => null,
                'failure_reason' => 'Uploaded size does not match the declared size.',
            ]);

            return;
        }

        $attachment->update([
            'handoff_completed_at' => $attachment->handoff_completed_at ?? now(),
            's3_upload_id' => null,
            'upload_progress' => 100,
            'mime_type' => $head['content_type'] ?? $attachment->mime_type,
        ]);
        Storage::disk('local')->deleteDirectory('attachment-uploads/'.$attachment->id);

        VerifyAttachmentJob::dispatch($attachment->fresh());
    }

    private function abandonIfStale(S3MultipartService $uploads, Attachment $attachment, ?Carbon $activityAt): void
    {
        if ($activityAt === null || $activityAt->gt(now()->subMinutes(self::DELAY_MINUTES))) {
            $this->reschedule();

            return;
        }

        if ($attachment->s3_upload_id) {
            try {
                $uploads->abortUpload($attachment->file, (string) $attachment->s3_upload_id);
            } catch (Throwable $exception) {
                Log::warning('Failed to abort abandoned multipart upload: '.$exception->getMessage(), [
                    'attachment_id' => $attachment->id,
                ]);
            }
        }

        try {
            Storage::disk(Attachment::disk())->delete($attachment->file);
        } catch (Throwable) {
            // Best effort: an incomplete multipart upload has no object.
        }

        $attachment->delete();
    }

    private function reschedule(): void
    {
        // Delayed dispatches only take effect on real queue connections;
        // the sync driver would re-run this job inline endlessly.
        if (config('queue.default') === 'sync') {
            return;
        }

        dispatch(new self($this->attachmentId))
            ->delay(now()->addMinutes(self::DELAY_MINUTES));
    }
}
