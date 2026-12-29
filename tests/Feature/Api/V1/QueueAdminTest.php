<?php

namespace Tests\Feature\Api\V1;

use App\Models\Attachment;
use App\Models\User;
use App\Services\S3MultipartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

class QueueAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.attachments_disk' => 's3']);
        Storage::fake('s3');
        Storage::fake('local');

        $this->admin = User::factory()->admin()->create();
        Sanctum::actingAs($this->admin);
    }

    public function test_regular_user_cannot_access_queue_admin(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/queue/workers')->assertForbidden();
        $this->postJson('/api/v1/queue/attachments/reset-stuck')->assertForbidden();
        $this->postJson('/api/v1/queue/kill/999999')->assertForbidden();
    }

    public function test_admin_can_list_workers_and_stuck_attachments(): void
    {
        $stale = $this->makeStale(Attachment::factory()->uploading()->create());
        $fresh = Attachment::factory()->uploading()->create();
        $ready = $this->makeStale(Attachment::factory()->create());

        $this->getJson('/api/v1/queue/workers')
            ->assertOk()
            ->assertJsonPath('data.workers', fn (mixed $workers): bool => is_array($workers))
            ->assertJsonPath('data.reserved_jobs', [])
            ->assertJsonPath('data.stuck_attachments.*.id', fn (array $ids): bool => $ids === [$stale->id]);

        $this->assertNotSame($fresh->id, $ready->id);
    }

    public function test_admin_can_reset_stuck_attachment_fresh(): void
    {
        $attachment = Attachment::factory()->processing()->create([
            's3_upload_id' => 'test-upload-id',
            'upload_progress' => 40,
        ]);
        Storage::disk('s3')->put($attachment->file, '%PDF-1.7 fake');
        Storage::disk('local')->put('attachment-uploads/'.$attachment->id.'/chunk-0', 'chunk-bytes');

        $this->insertJob($this->partJobPayload($attachment->id));
        $this->insertJob($this->partJobPayload($attachment->id));
        $this->insertJob($this->verifyJobPayload($attachment->id));
        $this->insertJob($this->partJobPayload($attachment->id + 100));

        $this->mock(S3MultipartService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('abortUpload')->once()->andReturnNull();
        });

        $this->postJson('/api/v1/queue/attachments/'.$attachment->id.'/restart')
            ->assertOk()
            ->assertJsonPath('attachment_id', $attachment->id)
            ->assertJsonPath('deleted_jobs', 3)
            ->assertJsonPath('status', Attachment::STATUS_UPLOADING);

        $attachment->refresh();
        $this->assertNull($attachment->s3_upload_id);
        $this->assertNull($attachment->handoff_completed_at);
        $this->assertNull($attachment->verified_at);
        $this->assertNull($attachment->failure_reason);
        $this->assertSame(0, $attachment->upload_progress);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertFalse(Storage::disk('local')->exists('attachment-uploads/'.$attachment->id.'/chunk-0'));
        $this->assertFalse(Storage::disk('s3')->exists($attachment->file));
    }

    public function test_resetting_ready_attachment_conflicts(): void
    {
        $ready = Attachment::factory()->create();

        $this->postJson('/api/v1/queue/attachments/'.$ready->id.'/restart')
            ->assertStatus(409);
    }

    public function test_reset_stuck_attachments_only_resets_stuck(): void
    {
        $stale = $this->makeStale(Attachment::factory()->uploading()->create());
        $fresh = Attachment::factory()->processing()->create(['s3_upload_id' => 'keep-me']);

        $this->mock(S3MultipartService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('abortUpload')->once()->andReturnNull();
        });

        $this->postJson('/api/v1/queue/attachments/reset-stuck')
            ->assertOk()
            ->assertJsonPath('reset_attachments', [$stale->id]);

        $this->assertNull($stale->refresh()->s3_upload_id);
        $this->assertNotNull($fresh->refresh()->handoff_completed_at);
        $this->assertSame('keep-me', $fresh->s3_upload_id);
    }

    public function test_killing_a_non_worker_pid_is_rejected(): void
    {
        $this->postJson('/api/v1/queue/kill/999999')->assertStatus(422);
    }

    private function makeStale(Attachment $attachment): Attachment
    {
        $attachment->timestamps = false;
        $attachment->updated_at = now()->subMinutes(20);
        $attachment->save();

        return $attachment;
    }

    private function insertJob(string $payload): void
    {
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => $payload,
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ]);
    }

    private function partJobPayload(int $attachmentId): string
    {
        $command = 'O:21:"App\Jobs\UploadPartJob":4:{s:13:"attachmentId";i:'.$attachmentId.';s:11:"partNumber";i:1;}';

        return (string) json_encode([
            'uuid' => 'test-'.$attachmentId.'-part',
            'displayName' => 'App\Jobs\UploadPartJob',
            'job' => 'Illuminate\Queue\CallQueuedHandler@call',
            'data' => ['command' => $command, 'commandName' => 'App\Jobs\UploadPartJob'],
        ]);
    }

    private function verifyJobPayload(int $attachmentId): string
    {
        $command = 'O:25:"App\Jobs\VerifyAttachmentJob":1:{s:10:"attachment";O:20:"App\Models\Attachment":2:{s:2:"id";i:'.$attachmentId.';s:5:"table";s:11:"attachments";}}';

        return (string) json_encode([
            'uuid' => 'test-'.$attachmentId.'-verify',
            'displayName' => 'App\Jobs\VerifyAttachmentJob',
            'job' => 'Illuminate\Queue\CallQueuedHandler@call',
            'data' => ['command' => $command, 'commandName' => 'App\Jobs\VerifyAttachmentJob'],
        ]);
    }
}
