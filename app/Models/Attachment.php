<?php

namespace App\Models;

use App\Observers\AttachmentObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

#[Fillable(['correspondence_id', 'user_id', 'description', 'file', 'original_name', 'extension', 'mime_type', 'size_bytes', 's3_upload_id', 'failure_reason', 'upload_progress', 'handoff_completed_at', 'verified_at'])]
#[ObservedBy(AttachmentObserver::class)]
class Attachment extends Model
{
    use HasFactory;

    public const STATUS_UPLOADING = 'uploading';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    /** @var list<string> */
    public const ALLOWED_EXTENSIONS = [
        'pdf',
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff',
        'hap',
        'dwg', 'dwf',
        'zip', 'rar', '7z',
    ];

    /** @var array<string, string> */
    public const MIME_TYPES = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
        'tif' => 'image/tiff',
        'tiff' => 'image/tiff',
        'hap' => 'application/octet-stream',
        'dwg' => 'application/acad',
        'dwf' => 'application/dwf',
        'zip' => 'application/zip',
        'rar' => 'application/vnd.rar',
        '7z' => 'application/x-7z-compressed',
    ];

    /** 10 GiB per file. */
    public const MAX_SIZE_BYTES = 10737418240;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'upload_progress' => 'integer',
            'handoff_completed_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    /**
     * The attachment status is derived, not stored: handoff state
     * and the outcomes of its jobs (part uploads, completion,
     * verification) decide it.
     */
    public function derivedStatus(): string
    {
        if ($this->verified_at !== null) {
            return self::STATUS_READY;
        }

        if ($this->failure_reason !== null) {
            return self::STATUS_FAILED;
        }

        if ($this->handoff_completed_at === null) {
            return self::STATUS_UPLOADING;
        }

        return self::STATUS_PROCESSING;
    }

    protected static function booted(): void
    {
        static::updated(function (Attachment $attachment): void {
            if (($attachment->wasChanged('verified_at') || $attachment->wasChanged('failure_reason'))
                && ($attachment->verified_at !== null || $attachment->failure_reason !== null)) {
                $attachment->clearWatchdogJobs();
            }
        });
    }

    /**
     * Remove this attachment's pending watchdog job, if any. The
     * watchdog is a delayed safety net created at initiate; once the
     * attachment reaches a terminal state it has nothing left to do.
     */
    public function clearWatchdogJobs(): void
    {
        DB::table('jobs')
            ->where('payload', 'like', '%AbandonStaleUploadJob%')
            ->where('payload', 'like', '%attachmentId%')
            ->where('payload', 'like', "%;i:{$this->id};%")
            ->delete();
    }

    public static function disk(): string
    {
        return (string) config('filesystems.attachments_disk', 's3');
    }

    public function correspondence(): BelongsTo
    {
        // Column keeps its historical `correspondence_id` name.
        return $this->belongsTo(Correspondence::class, 'correspondence_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
