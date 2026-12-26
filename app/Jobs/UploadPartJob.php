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
 * Uploads one S3 multipart part from the staged temp chunks. Each
 * part is its own job; after uploading, the job refreshes the
 * attachment progress from S3's part list and, when every part is
 * present, finishes the file inline (complete + verify) so it reaches
 * the saved list without queueing behind the remaining files. A job
 * that exhausts its retries records the failure via failed().
 */
class UploadPartJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(
        public int $attachmentId,
        public int $partNumber,
        public int $partSize,
        public int $expectedSize,
    ) {}

    public function handle(S3MultipartService $uploads): void
    {
        $attachment = Attachment::find($this->attachmentId);

        if ($attachment === null
            || $attachment->verified_at !== null
            || $attachment->failure_reason !== null
            || ! $attachment->s3_upload_id) {
            return;
        }

        $offset = ($this->partNumber - 1) * $this->partSize;
        $buffer = $this->readTempRange($attachment, $offset, $this->expectedSize);

        if (strlen($buffer) !== $this->expectedSize) {
            throw new RuntimeException('Staged temp chunks are incomplete for part '.$this->partNumber);
        }

        $uploads->uploadPart($attachment->file, (string) $attachment->s3_upload_id, $this->partNumber, $buffer);

        $uploaded = $uploads->uploadedParts($attachment->file, (string) $attachment->s3_upload_id);
        $totalBytes = (int) $attachment->size_bytes;
        $uploadedBytes = 0;
        foreach (array_keys($uploaded['parts']) as $uploadedPartNumber) {
            $uploadedBytes += min($this->partSize, $totalBytes - ((int) $uploadedPartNumber - 1) * $this->partSize);
        }
        $attachment->update([
            'upload_progress' => $totalBytes > 0 ? (int) round($uploadedBytes / $totalBytes * 100) : 0,
        ]);

        // Use the part size this job was created with, not a fresh plan:
        // the part jobs may run in a worker that loaded an older part size.
        $expectedParts = (int) ceil($totalBytes / max(1, $this->partSize));
        if (count($uploaded['parts']) >= $expectedParts) {
            // Finish this file now (complete + verify inline) so it moves
            // to the saved list immediately instead of waiting behind the
            // remaining files' part jobs in the queue.
            (new CompleteMultipartUploadJob($this->attachmentId, $this->partSize))->handle($uploads);
            $freshAttachment = Attachment::find($this->attachmentId);
            if ($freshAttachment && $freshAttachment->derivedStatus() === Attachment::STATUS_PROCESSING) {
                (new VerifyAttachmentJob($freshAttachment))->handle($uploads);
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        $attachment = Attachment::find($this->attachmentId);

        if ($attachment !== null && $attachment->verified_at === null && $attachment->failure_reason === null) {
            $attachment->update(['failure_reason' => 'Upload failed.']);
        }
    }

    private function readTempRange(Attachment $attachment, int $offset, int $length): string
    {
        $paths = [];
        foreach (Storage::disk('local')->files('attachment-uploads/'.$attachment->id) as $path) {
            if (preg_match('/chunk-(\d+)$/', $path, $matches)) {
                $paths[(int) $matches[1]] = $path;
            }
        }
        ksort($paths);

        $buffer = '';
        $skip = $offset;
        $remaining = $length;

        foreach ($paths as $path) {
            if ($remaining <= 0) {
                break;
            }

            $chunkSize = (int) Storage::disk('local')->size($path);
            if ($skip >= $chunkSize) {
                $skip -= $chunkSize;

                continue;
            }

            $handle = fopen(Storage::disk('local')->path($path), 'rb');
            if ($handle === false) {
                throw new RuntimeException('Cannot open staged chunk: '.$path);
            }

            if ($skip > 0) {
                fseek($handle, $skip);
            }
            $toRead = min($remaining, $chunkSize - $skip);
            $skip = 0;

            while ($toRead > 0 && ! feof($handle)) {
                $data = fread($handle, min(1024 * 1024, $toRead));
                if ($data === false || $data === '') {
                    break;
                }
                $buffer .= $data;
                $toRead -= strlen($data);
                $remaining -= strlen($data);
            }

            fclose($handle);
        }

        return $buffer;
    }
}
