<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CompleteAttachmentUploadRequest;
use App\Http\Requests\Api\V1\InitiateAttachmentUploadRequest;
use App\Http\Requests\Api\V1\UpdateAttachmentRequest;
use App\Http\Resources\Api\V1\AttachmentResource;
use App\Jobs\AbandonStaleUploadJob;
use App\Jobs\UploadPartJob;
use App\Jobs\VerifyAttachmentJob;
use App\Models\Attachment;
use App\Models\Correspondence;
use App\Services\S3MultipartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class AttachmentController extends Controller
{
    public function __construct(private readonly S3MultipartService $multipart) {}

    public function index(Request $request, Correspondence $correspondence): AnonymousResourceCollection
    {
        abort_unless($request->user()?->can('viewAttachments', $correspondence) ?? false, 403);
        $this->assertCorrespondenceVisible($request, $correspondence);

        $query = $correspondence->attachments()->oldest('id');

        // Users who can upload also see in-flight rows (uploading/processing);
        // everyone else only sees finished attachments.
        if (! ($request->user()?->can('createAttachments', $correspondence) ?? false)) {
            $query->whereNotNull('verified_at');
        }

        return AttachmentResource::collection($query->get());
    }

    public function initiateUpload(InitiateAttachmentUploadRequest $request, Correspondence $correspondence): JsonResponse
    {
        $this->assertCorrespondenceVisible($request, $correspondence);

        $validated = $request->validated();
        $filename = basename((string) $validated['filename']);
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $description = $validated['description'] ?? pathinfo($filename, PATHINFO_FILENAME);
        $sizeBytes = (int) $validated['size_bytes'];
        $mimeType = Attachment::MIME_TYPES[$extension] ?? 'application/octet-stream';

        $key = 'Attachments/'.$correspondence->id.'/'.Str::uuid().'.'.$extension;

        // The browser uploads parts directly to S3 with presigned URLs,
        // so the multipart upload must exist before any part is sent.
        $uploadId = null;

        if (Attachment::disk() === 's3') {
            try {
                $uploadId = $this->multipart->createUpload($key, $mimeType);
            } catch (Throwable $exception) {
                Log::error('Failed to create multipart upload: '.$exception->getMessage(), [
                    'correspondence_id' => $correspondence->id,
                    'file' => $key,
                ]);

                return response()->json(['message' => 'Failed to start the upload.'], 502);
            }
        }

        $attachment = Attachment::create([
            'correspondence_id' => $correspondence->id,
            'user_id' => $request->user()->id,
            'description' => $description !== '' ? $description : $filename,
            'file' => $key,
            'original_name' => $filename,
            'extension' => $extension,
            'mime_type' => $mimeType,
            'size_bytes' => $sizeBytes,
            's3_upload_id' => $uploadId,
        ]);

        // Upload watchdog: if the browser disappears before handoff or
        // completion, this delayed job finishes from S3 parts when
        // possible, or abandons the stale attempt.
        AbandonStaleUploadJob::dispatch($attachment->id)
            ->delay(now()->addMinutes(AbandonStaleUploadJob::DELAY_MINUTES));

        return response()->json([
            'data' => (new AttachmentResource($attachment))->toArray($request),
        ], 201);
    }

    public function uploadPartUrls(Request $request, Correspondence $correspondence, Attachment $attachment): JsonResponse
    {
        $this->assertUploadOwner($request, $correspondence, $attachment);

        $from = max(1, (int) $request->query('from', 1));
        $count = min(100, max(1, (int) $request->query('count', 100)));
        $partsCount = $this->multipart->planParts((int) $attachment->size_bytes)['parts_count'];
        $to = min($partsCount, $from + $count - 1);

        $urls = [];
        for ($partNumber = $from; $partNumber <= $to; $partNumber++) {
            $urls[] = [
                'part_number' => $partNumber,
                'url' => $this->multipart->presignPart($attachment->file, (string) $attachment->s3_upload_id, $partNumber),
            ];
        }

        return response()->json([
            'data' => [
                'urls' => $urls,
                'part_size' => $this->multipart->planParts((int) $attachment->size_bytes)['part_size'],
                'parts_count' => $partsCount,
            ],
        ]);
    }

    public function uploadedParts(Request $request, Correspondence $correspondence, Attachment $attachment): JsonResponse
    {
        $this->assertCorrespondenceVisible($request, $correspondence);
        abort_unless($attachment->user_id === $request->user()->id, 403);

        $derivedStatus = $attachment->derivedStatus();

        if ($derivedStatus !== Attachment::STATUS_UPLOADING || ! $attachment->s3_upload_id) {
            return response()->json([
                'data' => [
                    'status' => $derivedStatus,
                    'parts' => [],
                    'last_activity_at' => null,
                    'failure_reason' => $attachment->failure_reason,
                ],
            ]);
        }

        $uploaded = $this->multipart->uploadedParts($attachment->file, (string) $attachment->s3_upload_id);

        // A resumed browser session counts as recent activity so the
        // watchdog does not abandon an upload that just restarted.
        $attachment->touch();

        return response()->json([
            'data' => [
                'status' => $derivedStatus,
                'parts' => $uploaded['parts'],
                'last_activity_at' => $uploaded['last_activity_at'],
                'failure_reason' => $attachment->failure_reason,
            ],
        ]);
    }

    public function uploadTempChunk(Request $request, Correspondence $correspondence, Attachment $attachment): JsonResponse
    {
        $this->assertHandoffOwner($request, $correspondence, $attachment);

        $validated = $request->validate([
            'index' => ['required', 'integer', 'min:0'],
            'chunk' => ['required', 'file', 'max:16384'],
        ]);

        $index = (int) $validated['index'];
        $path = 'attachment-uploads/'.$attachment->id.'/chunk-'.$index;
        $existed = Storage::disk('local')->exists($path);
        Storage::disk('local')->put(
            $path,
            $request->file('chunk')->get(),
        );

        if (! $existed && (int) $attachment->size_bytes > 0) {
            $receivedBytes = (int) round(((int) $attachment->upload_progress / 100) * (int) $attachment->size_bytes)
                + (int) $request->file('chunk')->getSize();
            $attachment->update([
                'upload_progress' => min(100, (int) round($receivedBytes / (int) $attachment->size_bytes * 100)),
            ]);
        } else {
            $attachment->touch();
        }

        return response()->json(['data' => ['index' => $index]]);
    }

    public function tempStatus(Request $request, Correspondence $correspondence, Attachment $attachment): JsonResponse
    {
        $this->assertCorrespondenceVisible($request, $correspondence);
        abort_unless($attachment->user_id === $request->user()->id, 403);

        $receivedChunks = [];
        $receivedBytes = 0;
        if ($attachment->handoff_completed_at === null) {
            foreach (Storage::disk('local')->files('attachment-uploads/'.$attachment->id) as $path) {
                if (preg_match('/chunk-(\d+)$/', $path, $matches)) {
                    $receivedChunks[] = (int) $matches[1];
                    $receivedBytes += (int) Storage::disk('local')->size($path);
                }
            }
            sort($receivedChunks);
        }

        return response()->json([
            'data' => [
                'status' => $attachment->derivedStatus(),
                'received_chunks' => $receivedChunks,
                'received_bytes' => $receivedBytes,
                'upload_progress' => (int) $attachment->upload_progress,
                'handoff_completed' => $attachment->handoff_completed_at !== null,
                'failure_reason' => $attachment->failure_reason,
            ],
        ]);
    }

    public function completeTempHandoff(Request $request, Correspondence $correspondence, Attachment $attachment): JsonResponse
    {
        $this->assertHandoffOwner($request, $correspondence, $attachment);

        $validated = $request->validate([
            'total_chunks' => ['required', 'integer', 'min:0'],
        ]);
        $totalChunks = (int) $validated['total_chunks'];

        $receivedChunks = [];
        $receivedBytes = 0;
        foreach (Storage::disk('local')->files('attachment-uploads/'.$attachment->id) as $path) {
            if (preg_match('/chunk-(\d+)$/', $path, $matches)) {
                $receivedChunks[] = (int) $matches[1];
                $receivedBytes += (int) Storage::disk('local')->size($path);
            }
        }
        sort($receivedChunks);

        $expectedChunks = $totalChunks > 0 ? range(0, $totalChunks - 1) : [];
        if ($receivedChunks !== $expectedChunks || $receivedBytes !== (int) $attachment->size_bytes) {
            abort(422, 'Uploaded chunks do not match the declared size.');
        }

        $attachment->update([
            'handoff_completed_at' => now(),
            'upload_progress' => 0,
        ]);

        if ((int) $attachment->size_bytes === 0) {
            $attachment->update(['failure_reason' => 'Uploaded size does not match the declared size.']);
        } else {
            $uploadId = $this->multipart->createUpload($attachment->file, $attachment->mime_type);
            $attachment->update(['s3_upload_id' => $uploadId]);

            $plan = $this->multipart->planParts((int) $attachment->size_bytes);
            $partSize = (int) $plan['part_size'];
            $partsCount = (int) $plan['parts_count'];
            $jobs = [];
            for ($partNumber = 1; $partNumber <= $partsCount; $partNumber++) {
                $expectedSize = min($partSize, (int) $attachment->size_bytes - ($partNumber - 1) * $partSize);
                if ($expectedSize < 1) {
                    break;
                }
                $jobs[] = new UploadPartJob($attachment->id, $partNumber, $partSize, $expectedSize);
            }

            foreach ($jobs as $job) {
                dispatch($job);
            }
        }

        return response()->json([
            'data' => [
                'status' => $attachment->fresh()->derivedStatus(),
                'handoff_completed' => true,
            ],
        ]);
    }

    public function completeUpload(CompleteAttachmentUploadRequest $request, Correspondence $correspondence, Attachment $attachment): AttachmentResource|JsonResponse
    {
        $this->assertUploadOwner($request, $correspondence, $attachment);

        /** @var array<int, array{part_number: int, etag: string}> $parts */
        $parts = $request->validated()['parts'];

        try {
            $this->multipart->completeUpload($attachment->file, (string) $attachment->s3_upload_id, $parts);
        } catch (Throwable $exception) {
            Log::error('Failed to complete multipart upload: '.$exception->getMessage(), [
                'attachment_id' => $attachment->id,
            ]);

            return response()->json(['message' => 'Failed to complete the upload.'], 502);
        }

        $head = $this->multipart->head($attachment->file);

        if ($head['size'] === null || $head['size'] !== (int) $attachment->size_bytes) {
            Storage::disk(Attachment::disk())->delete($attachment->file);
            $attachment->update([
                's3_upload_id' => null,
                'failure_reason' => 'Uploaded size does not match the declared size.',
            ]);

            return response()->json(['message' => 'Uploaded size does not match the declared size.'], 422);
        }

        $attachment->update([
            'handoff_completed_at' => $attachment->handoff_completed_at ?? now(),
            's3_upload_id' => null,
            'upload_progress' => 100,
            'mime_type' => $head['content_type'] ?? $attachment->mime_type,
        ]);

        VerifyAttachmentJob::dispatch($attachment);

        return new AttachmentResource($attachment);
    }

    public function abortUpload(Request $request, Correspondence $correspondence, Attachment $attachment): JsonResponse
    {
        abort_unless($request->user()?->can('createAttachments', $correspondence) ?? false, 403);
        $this->assertCorrespondenceVisible($request, $correspondence);
        abort_unless($attachment->user_id === $request->user()->id, 403);

        $derivedStatus = $attachment->derivedStatus();
        if ($derivedStatus === Attachment::STATUS_READY || $derivedStatus === Attachment::STATUS_FAILED) {
            abort(409, 'Upload is not in progress.');
        }

        if ($attachment->s3_upload_id) {
            try {
                $this->multipart->abortUpload($attachment->file, (string) $attachment->s3_upload_id);
            } catch (Throwable $exception) {
                Log::warning('Failed to abort multipart upload: '.$exception->getMessage(), [
                    'attachment_id' => $attachment->id,
                ]);
            }
        }

        $attachment->delete();

        return response()->json(['message' => 'Upload cancelled.']);
    }

    public function download(Request $request, Correspondence $correspondence, Attachment $attachment): RedirectResponse|JsonResponse
    {
        abort_unless($request->user()?->can('downloadAttachments', $correspondence) ?? false, 403);
        $this->assertCorrespondenceVisible($request, $correspondence);

        if ($attachment->derivedStatus() !== Attachment::STATUS_READY) {
            abort(409, 'Attachment is not ready yet.');
        }

        if (! Storage::disk(Attachment::disk())->exists($attachment->file)) {
            abort(404, 'File not found.');
        }

        $filename = $attachment->original_name ?? basename((string) $attachment->file);
        $inline = $request->boolean('inline')
            && in_array(strtolower((string) $attachment->extension), ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true);
        $url = $this->multipart->downloadUrl(
            $attachment->file,
            $inline,
            $filename,
            $attachment->mime_type,
        );

        // JSON callers (the SPA button) fetch the signed URL and open it
        // themselves; plain navigations follow the redirect directly.
        // The signed URL is short-lived (5 minutes); bytes transfer
        // browser-to-S3 directly, never through this PHP request.
        if ($request->expectsJson()) {
            return response()->json([
                'data' => [
                    'url' => $url,
                    'expires_at' => now()->addMinutes(5)->toISOString(),
                ],
            ]);
        }

        return redirect()->away($url);
    }

    public function update(UpdateAttachmentRequest $request, Correspondence $correspondence, Attachment $attachment): AttachmentResource
    {
        $this->assertCorrespondenceVisible($request, $correspondence);

        $attachment->update($request->validated());

        return new AttachmentResource($attachment);
    }

    public function destroy(Request $request, Correspondence $correspondence, Attachment $attachment): JsonResponse
    {
        abort_unless($request->user()?->can('deleteAttachments', $correspondence) ?? false, 403);
        $this->assertCorrespondenceVisible($request, $correspondence);

        $attachment->delete();

        return response()->json(['message' => 'Attachment deleted successfully']);
    }

    private function assertHandoffOwner(Request $request, Correspondence $correspondence, Attachment $attachment): void
    {
        abort_unless($request->user()?->can('createAttachments', $correspondence) ?? false, 403);
        $this->assertCorrespondenceVisible($request, $correspondence);
        abort_unless($attachment->user_id === $request->user()->id, 403);

        if ($attachment->handoff_completed_at !== null) {
            abort(409, 'Upload is not in progress.');
        }
    }

    private function assertUploadOwner(Request $request, Correspondence $correspondence, Attachment $attachment): void
    {
        abort_unless($request->user()?->can('createAttachments', $correspondence) ?? false, 403);
        $this->assertCorrespondenceVisible($request, $correspondence);
        abort_unless($attachment->user_id === $request->user()->id, 403);

        if ($attachment->derivedStatus() !== Attachment::STATUS_UPLOADING || ! $attachment->s3_upload_id) {
            abort(409, 'Upload is not in progress.');
        }
    }

    private function assertCorrespondenceVisible(Request $request, Correspondence $correspondence): void
    {
        $user = $request->user();
        $partyId = $user?->party_id;

        if ($partyId === null || ($user?->hasPermission('correspondences.viewAll') ?? false)) {
            return;
        }

        abort_unless(
            (int) $correspondence->from_id === (int) $partyId
            || (int) $correspondence->to_id === (int) $partyId,
            403,
        );
    }
}
