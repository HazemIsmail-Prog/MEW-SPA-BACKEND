<?php

namespace App\Console\Commands;

use App\Models\Attachment;
use App\Services\S3MultipartService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

#[Signature('attachments:cleanup-stale {--hours=24 : Abandon uploads not updated within this many hours}')]
#[Description('Abort and delete multipart uploads stuck in the uploading state')]
class CleanupStaleUploadsCommand extends Command
{
    public function __construct(private readonly S3MultipartService $multipart)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));

        $staleUploads = Attachment::whereNull('handoff_completed_at')
            ->whereNull('verified_at')
            ->whereNull('failure_reason')
            ->where('updated_at', '<', now()->subHours($hours))
            ->get();

        foreach ($staleUploads as $attachment) {
            if ($attachment->s3_upload_id) {
                try {
                    $this->multipart->abortUpload($attachment->file, (string) $attachment->s3_upload_id);
                } catch (Throwable $exception) {
                    Log::warning('Failed to abort stale multipart upload: '.$exception->getMessage(), [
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

        $this->info('Cleaned '.$staleUploads->count().' stale upload(s).');

        return self::SUCCESS;
    }
}
