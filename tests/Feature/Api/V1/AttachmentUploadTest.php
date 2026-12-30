<?php

namespace Tests\Feature\Api\V1;

use App\Jobs\AbandonStaleUploadJob;
use App\Jobs\CompleteMultipartUploadJob;
use App\Jobs\UploadPartJob;
use App\Jobs\VerifyAttachmentJob;
use App\Models\Attachment;
use App\Models\Correspondence;
use App\Models\User;
use App\Services\S3MultipartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

class AttachmentUploadTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Correspondence $correspondence;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.attachments_disk' => 's3']);
        Storage::fake('s3');

        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);

        // The correspondence involves the admin's current party so the
        // party-visibility assertions in the controller pass.
        $this->correspondence = Correspondence::factory()->create([
            'from_id' => $this->admin->party_id,
        ]);
    }

    private function mockMultipart(?int $headSize = null): MockInterface
    {
        return $this->mock(S3MultipartService::class, function (MockInterface $mock) use ($headSize): void {
            $mock->shouldReceive('createUpload')->andReturn('test-upload-id');
            $mock->shouldReceive('planParts')->andReturn([
                'part_size' => 10 * 1024 * 1024,
                'parts_count' => 2,
            ]);
            $mock->shouldReceive('presignPart')->andReturn('https://s3.test/part-url');
            $mock->shouldReceive('completeUpload');
            $mock->shouldReceive('abortUpload');
            $mock->shouldReceive('uploadedParts')->andReturn(['parts' => [], 'last_activity_at' => null]);
            $mock->shouldReceive('head')->andReturn([
                'size' => $headSize,
                'content_type' => 'application/pdf',
            ]);
            $mock->shouldReceive('readRange')
                ->andReturnUsing(fn (string $key, int $start, int $length): string => substr((string) Storage::disk('s3')->get($key), $start, $length));
            $mock->shouldReceive('downloadUrl')->andReturn('https://s3.test/signed-file');
        });
    }

    public function test_admin_can_initiate_upload_session_with_prefilled_description(): void
    {
        $this->mockMultipart();

        $response = $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads', [
            'filename' => 'Official Letter.pdf',
            'size_bytes' => 20000000,
        ])->assertCreated()
            ->assertJsonPath('data.status', Attachment::STATUS_UPLOADING)
            ->assertJsonPath('data.description', 'Official Letter')
            ->assertJsonPath('data.original_name', 'Official Letter.pdf')
            ->assertJsonPath('data.extension', 'pdf')
            ->assertJsonPath('data.s3_upload_id', null)
            ->assertJsonPath('data.upload_progress', 0);

        $id = $response->json('data.id');
        $attachment = Attachment::find($id);

        $this->assertNotNull($attachment);
        $this->assertSame($this->admin->id, $attachment->user_id);
        // Direct-to-S3 uploads need the multipart upload created at initiate.
        $this->assertSame('test-upload-id', $attachment->s3_upload_id);
        $this->assertStringStartsWith('Attachments/'.$this->correspondence->id.'/', $attachment->file);
        $response->assertJsonMissingPath('data.file');
        $response->assertJsonMissingPath('data.file_path');
    }

    public function test_initiate_rejects_disallowed_extension_and_oversize(): void
    {
        $this->mockMultipart();

        $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads', [
            'filename' => 'malware.exe',
            'size_bytes' => 1024,
        ])->assertUnprocessable()->assertJsonValidationErrors('filename');

        $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads', [
            'filename' => 'huge.pdf',
            'size_bytes' => Attachment::MAX_SIZE_BYTES + 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('size_bytes');
    }

    public function test_regular_user_cannot_initiate_upload(): void
    {
        $this->mockMultipart();
        Sanctum::actingAs(User::factory()->regularUser()->create());

        $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads', [
            'filename' => 'letter.pdf',
            'size_bytes' => 1024,
        ])->assertForbidden();
    }

    public function test_party_outsider_cannot_initiate_or_download(): void
    {
        $this->mockMultipart();

        // A different admin (different current party) with upload permission.
        $outsider = User::factory()->admin()->create();
        Sanctum::actingAs($outsider);

        $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads', [
            'filename' => 'letter.pdf',
            'size_bytes' => 1024,
        ])->assertForbidden();

        $attachment = Attachment::factory()->for($this->correspondence, 'correspondence')->create([
            'file' => 'Attachments/'.$this->correspondence->id.'/ready.pdf',
        ]);
        Storage::disk('s3')->put($attachment->file, '%PDF-1.7 fake');

        $this->get('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/'.$attachment->id.'/download')
            ->assertForbidden();
    }

    public function test_upload_part_urls_requires_owner_and_returns_requested_range(): void
    {
        $this->mockMultipart();

        $attachment = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create([
            'user_id' => $this->admin->id,
            'size_bytes' => 20000000,
        ]);

        $this->getJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads/'.$attachment->id.'/parts?from=2&count=1')
            ->assertOk()
            ->assertJsonPath('data.urls.0.part_number', 2)
            ->assertJsonPath('data.urls.0.url', 'https://s3.test/part-url')
            ->assertJsonPath('data.parts_count', 2);

        $other = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create([
            'user_id' => User::factory()->admin()->create()->id,
        ]);

        $this->getJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads/'.$other->id.'/parts')
            ->assertForbidden();
    }

    public function test_complete_marks_processing_and_dispatches_verify_job(): void
    {
        Queue::fake();
        $this->mockMultipart(headSize: 20000000);

        $attachment = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create([
            'user_id' => $this->admin->id,
            'size_bytes' => 20000000,
        ]);

        $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads/'.$attachment->id.'/complete', [
            'parts' => [
                ['part_number' => 1, 'etag' => '"abc"'],
                ['part_number' => 2, 'etag' => 'def'],
            ],
        ])->assertOk()->assertJsonPath('data.status', Attachment::STATUS_PROCESSING);

        Queue::assertPushed(VerifyAttachmentJob::class);
        $this->assertNotNull($attachment->fresh()->handoff_completed_at);
        $this->assertDatabaseHas('attachments', [
            'id' => $attachment->id,
            's3_upload_id' => null,
        ]);
        $this->assertSame(Attachment::STATUS_PROCESSING, $attachment->fresh()->derivedStatus());
    }

    public function test_complete_size_mismatch_fails_attachment(): void
    {
        $this->mockMultipart(headSize: 999);

        $attachment = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create([
            'user_id' => $this->admin->id,
            'size_bytes' => 20000000,
        ]);

        $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads/'.$attachment->id.'/complete', [
            'parts' => [
                ['part_number' => 1, 'etag' => 'abc'],
            ],
        ])->assertUnprocessable();

        $this->assertSame(Attachment::STATUS_FAILED, $attachment->fresh()->derivedStatus());
    }

    public function test_verify_job_marks_valid_pdf_ready_and_invalid_content_failed(): void
    {
        $uploads = $this->mock(S3MultipartService::class);
        $uploads->shouldReceive('firstBytes')
            ->andReturnUsing(fn (string $key): string => substr((string) Storage::disk('s3')->get($key), 0, 65536));

        $valid = Attachment::factory()->processing()->for($this->correspondence, 'correspondence')->create([
            'file' => 'Attachments/'.$this->correspondence->id.'/valid.pdf',
        ]);
        Storage::disk('s3')->put($valid->file, "%PDF-1.7\nsome content");

        (new VerifyAttachmentJob($valid))->handle($uploads);

        $this->assertNotNull($valid->fresh()->verified_at);
        $this->assertDatabaseHas('attachments', [
            'id' => $valid->id,
            'mime_type' => 'application/pdf',
        ]);

        $invalid = Attachment::factory()->processing()->for($this->correspondence, 'correspondence')->create([
            'file' => 'Attachments/'.$this->correspondence->id.'/invalid.pdf',
        ]);
        Storage::disk('s3')->put($invalid->file, 'this is not a pdf');

        (new VerifyAttachmentJob($invalid))->handle($uploads);

        $this->assertSame(Attachment::STATUS_FAILED, $invalid->fresh()->derivedStatus());
        Storage::disk('s3')->assertMissing($invalid->file);
    }

    public function test_download_redirects_to_signed_url_for_authorized_viewer(): void
    {
        $this->mockMultipart();

        $viewer = User::factory()->regularUser()->create();
        $correspondence = Correspondence::factory()->create(['from_id' => $viewer->party_id]);

        $attachment = Attachment::factory()->for($correspondence, 'correspondence')->create([
            'file' => 'Attachments/'.$correspondence->id.'/ready.pdf',
        ]);
        Storage::disk('s3')->put($attachment->file, '%PDF-1.7 fake');

        Sanctum::actingAs($viewer);

        $this->get('/api/v1/correspondences/'.$correspondence->id.'/attachments/'.$attachment->id.'/download')
            ->assertRedirect('https://s3.test/signed-file');
    }

    public function test_download_returns_signed_url_json_for_api_callers(): void
    {
        $this->mockMultipart();

        $attachment = Attachment::factory()->for($this->correspondence, 'correspondence')->create([
            'file' => 'Attachments/'.$this->correspondence->id.'/ready.pdf',
        ]);
        Storage::disk('s3')->put($attachment->file, '%PDF-1.7 fake');

        $this->getJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/'.$attachment->id.'/download')
            ->assertOk()
            ->assertJsonPath('data.url', 'https://s3.test/signed-file')
            ->assertJsonPath('data.expires_at', function (mixed $value): bool {
                return is_string($value) && $value !== '';
            });
    }

    public function test_download_inline_only_for_previewable_extensions(): void
    {
        $attachment = Attachment::factory()->for($this->correspondence, 'correspondence')->create([
            'file' => 'Attachments/'.$this->correspondence->id.'/ready.pdf',
            'original_name' => 'ready.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
        ]);
        Storage::disk('s3')->put($attachment->file, '%PDF-1.7 fake');

        $this->mock(S3MultipartService::class, function (MockInterface $mock) use ($attachment): void {
            $mock->shouldReceive('downloadUrl')
                ->with($attachment->file, true, 'ready.pdf', 'application/pdf')
                ->andReturn('https://s3.test/inline');
        });

        $this->getJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/'.$attachment->id.'/download?inline=1')
            ->assertOk()
            ->assertJsonPath('data.url', 'https://s3.test/inline');
    }

    public function test_guest_cannot_download_attachment(): void
    {
        $attachment = Attachment::factory()->for($this->correspondence, 'correspondence')->create([
            'file' => 'Attachments/'.$this->correspondence->id.'/ready.pdf',
        ]);
        Storage::disk('s3')->put($attachment->file, '%PDF-1.7 fake');

        auth()->forgetGuards();

        $this->getJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/'.$attachment->id.'/download')
            ->assertUnauthorized();
    }

    public function test_service_download_disposition_encodes_arabic_filename(): void
    {
        // The fake disk cannot presign, so assert the disposition header
        // value itself: RFC 5987 filename* (percent-encoded.UTF-8) plus
        // an ASCII fallback — raw Arabic makes S3 reject the request.
        $method = new \ReflectionMethod(S3MultipartService::class, 'contentDisposition');
        $method->setAccessible(true);
        $disposition = $method->invoke(new S3MultipartService, true, 'اذن عمل.pdf');

        $this->assertStringContainsString("filename*=UTF-8''%D8%A7%D8%B0%D9%86%20%D8%B9%D9%85%D9%84.pdf", $disposition);
        $this->assertStringContainsString('filename="___ ___.pdf"', $disposition);
    }

    public function test_login_route_redirects_guests_to_spa_login(): void
    {
        $this->get('/api/v1/login')
            ->assertRedirect(rtrim((string) config('app.frontend_url'), '/').'/login');
    }

    public function test_download_rejects_unready_and_missing_files(): void
    {
        $this->mockMultipart();

        $uploading = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create();
        $this->get('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/'.$uploading->id.'/download')
            ->assertConflict();

        $missing = Attachment::factory()->for($this->correspondence, 'correspondence')->create([
            'file' => 'Attachments/'.$this->correspondence->id.'/missing.pdf',
        ]);
        $this->get('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/'.$missing->id.'/download')
            ->assertNotFound();
    }

    public function test_viewer_index_only_sees_ready_and_never_exposes_file_keys(): void
    {
        $ready = Attachment::factory()->for($this->correspondence, 'correspondence')->create();
        Attachment::factory()->processing()->for($this->correspondence, 'correspondence')->create();

        $viewer = User::factory()->regularUser()->create();
        $correspondence = Correspondence::factory()->create(['from_id' => $viewer->party_id]);
        $visible = Attachment::factory()->for($correspondence, 'correspondence')->create();
        Attachment::factory()->processing()->for($correspondence, 'correspondence')->create();

        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/correspondences/'.$correspondence->id.'/attachments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $visible->id)
            ->assertJsonMissingPath('data.0.file')
            ->assertJsonMissingPath('data.0.file_path')
            ->assertJsonMissingPath('data.0.s3_upload_id');
    }

    public function test_creator_index_includes_uploading_attempts(): void
    {
        $ready = Attachment::factory()->for($this->correspondence, 'correspondence')->create();
        $processing = Attachment::factory()->processing()->for($this->correspondence, 'correspondence')->create();
        $failed = Attachment::factory()->for($this->correspondence, 'correspondence')->create([
            'verified_at' => null,
            'failure_reason' => 'Upload failed.',
        ]);
        $uploading = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create();

        $ids = collect($this->getJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->json('data'))->pluck('id');

        $this->assertContains($ready->id, $ids);
        $this->assertContains($processing->id, $ids);
        $this->assertContains($failed->id, $ids);
        $this->assertContains($uploading->id, $ids);
    }

    public function test_correspondence_index_includes_attachments_count(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $correspondence = Correspondence::factory()->create(['from_id' => $superAdmin->party_id]);
        Attachment::factory()->count(2)->for($correspondence, 'correspondence')->create();
        Attachment::factory()->uploading()->for($correspondence, 'correspondence')->create();

        Sanctum::actingAs($superAdmin);

        $item = collect($this->getJson('/api/v1/correspondences')->assertOk()->json('data'))
            ->firstWhere('id', $correspondence->id);

        $this->assertNotNull($item);
        $this->assertSame(3, $item['attachments_count']);
    }

    public function test_correspondence_index_includes_incomplete_attachments_count(): void
    {
        $superAdmin = User::factory()->superAdmin()->create();
        $correspondence = Correspondence::factory()->create(['from_id' => $superAdmin->party_id]);
        Attachment::factory()->count(2)->for($correspondence, 'correspondence')->create();
        Attachment::factory()->uploading()->for($correspondence, 'correspondence')->create();
        Attachment::factory()->processing()->for($correspondence, 'correspondence')->create();
        Attachment::factory()->for($correspondence, 'correspondence')->create([
            'verified_at' => null,
            'failure_reason' => 'Upload failed.',
        ]);
        $completed = Correspondence::factory()->create(['from_id' => $superAdmin->party_id]);
        Attachment::factory()->count(2)->for($completed, 'correspondence')->create();

        Sanctum::actingAs($superAdmin);

        $items = collect($this->getJson('/api/v1/correspondences')->assertOk()->json('data'));
        $item = $items->firstWhere('id', $correspondence->id);
        $completedItem = $items->firstWhere('id', $completed->id);

        $this->assertNotNull($item);
        $this->assertSame(3, $item['incomplete_attachments_count']);
        $this->assertNotNull($completedItem);
        $this->assertSame(0, $completedItem['incomplete_attachments_count']);
    }

    public function test_service_presigns_part_url_without_network(): void
    {
        $service = new S3MultipartService;
        $url = $service->presignPart('Attachments/1/test.pdf', 'fake-upload-id', 2);

        $this->assertStringContainsString('partNumber=2', $url);
        $this->assertStringContainsString('uploadId=fake-upload-id', $url);
        $this->assertStringContainsString('X-Amz-Signature', $url);
    }

    public function test_admin_can_update_description_abort_and_delete(): void
    {
        $this->mockMultipart();

        $uploading = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create([
            'user_id' => $this->admin->id,
        ]);

        $this->deleteJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads/'.$uploading->id)
            ->assertOk();
        $this->assertDatabaseMissing('attachments', ['id' => $uploading->id]);

        $ready = Attachment::factory()->for($this->correspondence, 'correspondence')->create([
            'file' => 'Attachments/'.$this->correspondence->id.'/delete-me.pdf',
        ]);
        Storage::disk('s3')->put($ready->file, '%PDF-1.7 fake');

        $this->putJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/'.$ready->id, [
            'description' => 'Renamed description',
        ])->assertOk()->assertJsonPath('data.description', 'Renamed description');

        $this->deleteJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/'.$ready->id)
            ->assertOk();
        $this->assertDatabaseMissing('attachments', ['id' => $ready->id]);
        Storage::disk('s3')->assertMissing($ready->file);
    }

    public function test_cleanup_stale_uploads_aborts_and_deletes_only_stale_uploading_rows(): void
    {
        $this->mockMultipart();

        $stale = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create();
        DB::table('attachments')->where('id', $stale->id)->update([
            'updated_at' => now()->subDays(2),
        ]);

        $fresh = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create();

        $ready = Attachment::factory()->for($this->correspondence, 'correspondence')->create([
            'file' => 'Attachments/'.$this->correspondence->id.'/ready.pdf',
        ]);
        DB::table('attachments')->where('id', $ready->id)->update([
            'updated_at' => now()->subDays(2),
        ]);

        $this->artisan('attachments:cleanup-stale')->assertExitCode(0);

        $this->assertDatabaseMissing('attachments', ['id' => $stale->id]);
        $this->assertDatabaseHas('attachments', ['id' => $fresh->id]);
        $this->assertDatabaseHas('attachments', ['id' => $ready->id]);
    }

    public function test_initiate_dispatches_stale_upload_watchdog_job(): void
    {
        Queue::fake();
        $this->mockMultipart();

        $id = $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads', [
            'filename' => 'Watchdog.pdf',
            'size_bytes' => 20000000,
        ])->assertCreated()->json('data.id');

        Queue::assertPushed(AbandonStaleUploadJob::class, fn ($job): bool => $job->attachmentId === $id);
    }

    public function test_watchdog_deletes_uploading_attachment_without_recent_part_activity(): void
    {
        $attachment = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create();
        DB::table('attachments')->where('id', $attachment->id)->update([
            'updated_at' => now()->subMinutes(20),
        ]);

        $this->mock(S3MultipartService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('uploadedParts')->andReturn([
                'parts' => [],
                'last_activity_at' => now()->subMinutes(20)->timestamp,
            ]);
            $mock->shouldReceive('planParts')->andReturn([
                'part_size' => 10 * 1024 * 1024,
                'parts_count' => 2,
            ]);
            $mock->shouldReceive('abortUpload');
        });

        (new AbandonStaleUploadJob($attachment->id))->handle(app(S3MultipartService::class));

        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
    }

    public function test_watchdog_keeps_uploading_attachment_with_recent_part_activity(): void
    {
        $attachment = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create();

        $this->mock(S3MultipartService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('uploadedParts')->andReturn([
                'parts' => [],
                'last_activity_at' => now()->timestamp,
            ]);
            $mock->shouldReceive('planParts')->andReturn([
                'part_size' => 10 * 1024 * 1024,
                'parts_count' => 2,
            ]);
            $mock->shouldNotReceive('abortUpload');
            $mock->shouldNotReceive('completeUpload');
        });

        (new AbandonStaleUploadJob($attachment->id))->handle(app(S3MultipartService::class));

        $this->assertSame(Attachment::STATUS_UPLOADING, $attachment->fresh()->derivedStatus());
    }

    public function test_uploaded_parts_endpoint_returns_s3_parts_for_resume(): void
    {
        $attachment = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create([
            'user_id' => $this->admin->id,
        ]);

        $this->mock(S3MultipartService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('uploadedParts')->andReturn([
                'parts' => [1 => 'etag1', 2 => 'etag2'],
                'last_activity_at' => 1234567890,
            ]);
        });

        $this->getJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads/'.$attachment->id.'/uploaded-parts')
            ->assertOk()
            ->assertJsonPath('data.status', Attachment::STATUS_UPLOADING)
            ->assertJsonPath('data.parts.1', 'etag1')
            ->assertJsonPath('data.parts.2', 'etag2')
            ->assertJsonPath('data.last_activity_at', 1234567890);
    }

    public function test_watchdog_completes_upload_when_all_parts_already_in_s3(): void
    {
        Queue::fake();

        $attachment = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create();

        $this->mock(S3MultipartService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('uploadedParts')->andReturn([
                'parts' => [1 => 'etag1', 2 => 'etag2'],
                'last_activity_at' => now()->timestamp,
            ]);
            $mock->shouldReceive('planParts')->andReturn([
                'part_size' => 10 * 1024 * 1024,
                'parts_count' => 2,
            ]);
            $mock->shouldReceive('completeUpload');
            $mock->shouldReceive('head')->andReturn([
                'size' => 12345,
                'content_type' => 'application/pdf',
            ]);
        });

        (new AbandonStaleUploadJob($attachment->id))->handle(app(S3MultipartService::class));

        $this->assertNotNull($attachment->fresh()->handoff_completed_at);
        $this->assertDatabaseHas('attachments', [
            'id' => $attachment->id,
            's3_upload_id' => null,
        ]);
        $this->assertSame(Attachment::STATUS_PROCESSING, $attachment->fresh()->derivedStatus());
        Queue::assertPushed(VerifyAttachmentJob::class);
    }

    public function test_temp_chunk_handoff_complete_dispatches_upload_part_batch(): void
    {
        Queue::fake();
        $this->mockMultipart();
        Storage::fake('local');

        $attachment = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create([
            'user_id' => $this->admin->id,
            'size_bytes' => 3,
            's3_upload_id' => null,
        ]);

        $this->post('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads/'.$attachment->id.'/temp-chunk', [
            'index' => 0,
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', 'abc'),
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.index', 0);

        $this->getJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads/'.$attachment->id.'/temp-status')
            ->assertOk()
            ->assertJsonPath('data.received_chunks.0', 0)
            ->assertJsonPath('data.received_bytes', 3)
            ->assertJsonPath('data.upload_progress', 100)
            ->assertJsonPath('data.handoff_completed', false);

        $this->postJson('/api/v1/correspondences/'.$this->correspondence->id.'/attachments/uploads/'.$attachment->id.'/temp-complete', [
            'total_chunks' => 1,
        ])->assertOk()->assertJsonPath('data.handoff_completed', true);

        Queue::assertPushed(UploadPartJob::class);
        $this->assertNotNull($attachment->fresh()->handoff_completed_at);
        $this->assertSame('test-upload-id', $attachment->fresh()->s3_upload_id);
    }

    public function test_upload_part_job_uploads_slice_from_temp_chunks(): void
    {
        Storage::fake('local');

        $attachment = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create([
            'user_id' => $this->admin->id,
            'size_bytes' => 6,
            's3_upload_id' => 'job-upload-id',
            'handoff_completed_at' => now(),
        ]);
        Storage::disk('local')->put('attachment-uploads/'.$attachment->id.'/chunk-0', 'aaaa');
        Storage::disk('local')->put('attachment-uploads/'.$attachment->id.'/chunk-1', 'bb');

        $capturedBody = null;
        $this->mock(S3MultipartService::class, function (MockInterface $mock) use (&$capturedBody): void {
            $mock->shouldReceive('uploadPart')
                ->andReturnUsing(function (string $key, string $uploadId, int $partNumber, mixed $body) use (&$capturedBody): string {
                    $capturedBody = $body;

                    return 'etag'.$partNumber;
                });
            $mock->shouldReceive('uploadedParts')->andReturn([
                'parts' => [2 => 'etag2'],
                'last_activity_at' => now()->timestamp,
            ]);
            $mock->shouldReceive('planParts')->andReturn([
                'part_size' => 4,
                'parts_count' => 2,
            ]);
        });

        (new UploadPartJob($attachment->id, 2, 4, 2))->handle(app(S3MultipartService::class));

        $this->assertSame('bb', $capturedBody);
    }

    public function test_last_part_job_completes_and_verifies_inline(): void
    {
        Queue::fake();
        Storage::fake('local');

        $attachment = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create([
            'user_id' => $this->admin->id,
            'size_bytes' => 6,
            's3_upload_id' => 'job-upload-id',
            'handoff_completed_at' => now(),
        ]);
        Storage::disk('local')->put('attachment-uploads/'.$attachment->id.'/chunk-0', 'aaaa');
        Storage::disk('local')->put('attachment-uploads/'.$attachment->id.'/chunk-1', 'bb');

        $this->mock(S3MultipartService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('uploadPart')->andReturn('etag2');
            $mock->shouldReceive('uploadedParts')->andReturn([
                'parts' => [1 => 'etag1', 2 => 'etag2'],
                'last_activity_at' => now()->timestamp,
            ]);
            $mock->shouldReceive('planParts')->andReturn([
                'part_size' => 4,
                'parts_count' => 2,
            ]);
            $mock->shouldReceive('completeUpload');
            $mock->shouldReceive('head')->andReturn([
                'size' => 6,
                'content_type' => 'application/pdf',
            ]);
            $mock->shouldReceive('firstBytes')->andReturn("%PDF-1.7\ncontent");
        });

        (new UploadPartJob($attachment->id, 2, 4, 2))->handle(app(S3MultipartService::class));

        $this->assertNotNull($attachment->fresh()->verified_at);
        $this->assertSame(Attachment::STATUS_READY, $attachment->fresh()->derivedStatus());
    }

    public function test_complete_multipart_job_completes_and_dispatches_verify(): void
    {
        Queue::fake();
        Storage::fake('local');

        $attachment = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create([
            'user_id' => $this->admin->id,
            'size_bytes' => 6,
            's3_upload_id' => 'job-upload-id',
            'handoff_completed_at' => now(),
        ]);
        Storage::disk('local')->put('attachment-uploads/'.$attachment->id.'/chunk-0', 'aaaa');
        Storage::disk('local')->put('attachment-uploads/'.$attachment->id.'/chunk-1', 'bb');

        $this->mock(S3MultipartService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('uploadedParts')->andReturn([
                'parts' => [1 => 'etag1', 2 => 'etag2'],
                'last_activity_at' => now()->timestamp,
            ]);
            $mock->shouldReceive('planParts')->andReturn([
                'part_size' => 4,
                'parts_count' => 2,
            ]);
            $mock->shouldReceive('completeUpload');
            $mock->shouldReceive('head')->andReturn([
                'size' => 6,
                'content_type' => 'application/pdf',
            ]);
        });

        (new CompleteMultipartUploadJob($attachment->id))->handle(app(S3MultipartService::class));

        $fresh = $attachment->fresh();
        $this->assertSame(Attachment::STATUS_PROCESSING, $fresh->derivedStatus());
        $this->assertDatabaseHas('attachments', [
            'id' => $attachment->id,
            's3_upload_id' => null,
            'upload_progress' => 100,
        ]);
        Queue::assertPushed(VerifyAttachmentJob::class);
        Storage::disk('local')->assertMissing('attachment-uploads/'.$attachment->id.'/chunk-0');
    }

    public function test_reaching_terminal_state_clears_pending_watchdog_job(): void
    {
        $attachment = Attachment::factory()->uploading()->for($this->correspondence, 'correspondence')->create();

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => 'App\Jobs\AbandonStaleUploadJob',
                'data' => [
                    'commandName' => 'App\Jobs\AbandonStaleUploadJob',
                    'command' => 'O:29:"App\Jobs\AbandonStaleUploadJob":1:{s:12:"attachmentId";i:'.$attachment->id.';}',
                ],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->addMinutes(15)->timestamp,
            'created_at' => now()->timestamp,
        ]);
        $this->assertSame(1, DB::table('jobs')->count());

        $attachment->update(['verified_at' => now()]);

        $this->assertSame(0, DB::table('jobs')->count());
    }
}
