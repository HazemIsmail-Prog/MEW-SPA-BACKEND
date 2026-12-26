<?php

namespace App\Observers;

use App\Models\Attachment;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class AttachmentObserver
{
    public function deleted(Attachment $attachment): void
    {
        $attachment->clearWatchdogJobs();

        try {
            Storage::disk('local')->deleteDirectory('attachment-uploads/'.$attachment->id);
        } catch (Throwable $exception) {
            Log::error('Failed to delete attachment temp upload: '.$exception->getMessage());
        }

        try {
            $deleted = Storage::disk(Attachment::disk())->delete($attachment->file);

            if (! $deleted && Storage::disk(Attachment::disk())->exists($attachment->file)) {
                Log::error('Failed to delete attachment file: '.$attachment->file);
            }
        } catch (Throwable $exception) {
            Log::error('Exception occurred while deleting attachment file: '.$exception->getMessage());
        }
    }
}
