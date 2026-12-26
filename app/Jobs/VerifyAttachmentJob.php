<?php

namespace App\Jobs;

use App\Models\Attachment;
use App\Services\S3MultipartService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class VerifyAttachmentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public Attachment $attachment) {}

    public function handle(S3MultipartService $uploads): void
    {
        $attachment = $this->attachment->fresh();

        if ($attachment === null || $attachment->derivedStatus() !== Attachment::STATUS_PROCESSING) {
            return;
        }

        try {
            // Range-read only the first 64 KB — never stream the whole
            // (potentially multi-GB) object just to check its signature.
            $header = $uploads->firstBytes($attachment->file, 65536);
        } catch (Throwable $exception) {
            Log::warning('Attachment verification read failed: '.$exception->getMessage(), [
                'attachment_id' => $attachment->id,
            ]);
            throw $exception;
        }

        $extension = strtolower((string) $attachment->extension);

        if (! $this->matchesSignature($header, $extension)) {
            Storage::disk(Attachment::disk())->delete($attachment->file);
            $attachment->update([
                'failure_reason' => 'File content does not match its extension.',
            ]);

            return;
        }

        $attachment->update([
            'verified_at' => now(),
            'mime_type' => Attachment::MIME_TYPES[$extension] ?? $attachment->mime_type,
            'failure_reason' => null,
        ]);
    }

    private function matchesSignature(string $header, string $extension): bool
    {
        return match ($extension) {
            'pdf' => str_starts_with($header, '%PDF-'),
            'jpg', 'jpeg' => str_starts_with($header, "\xFF\xD8\xFF"),
            'png' => str_starts_with($header, "\x89PNG\r\n\x1a\n"),
            'gif' => str_starts_with($header, 'GIF87a') || str_starts_with($header, 'GIF89a'),
            'webp' => str_starts_with($header, 'RIFF') && substr($header, 8, 4) === 'WEBP',
            'bmp' => str_starts_with($header, 'BM'),
            'tif', 'tiff' => str_starts_with($header, "II*\x00") || str_starts_with($header, "MM\x00*"),
            'zip' => str_starts_with($header, "PK\x03\x04")
                || str_starts_with($header, "PK\x05\x06")
                || str_starts_with($header, "PK\x07\x08"),
            'rar' => str_starts_with($header, "Rar!\x1A\x07\x00")
                || str_starts_with($header, "Rar!\x1A\x07\x01"),
            '7z' => str_starts_with($header, "7z\xBC\xAF\x27\x1C"),
            'dwg' => str_starts_with($header, 'AC10'),
            // DWF containers are ZIP-based (PK) or legacy "(DWF..." framed.
            'dwf' => str_starts_with($header, "PK\x03\x04") || str_contains(substr($header, 0, 32), '(DWF'),
            // No reliable magic for .hap; extension + size checks already applied.
            'hap' => true,
            default => false,
        };
    }
}
