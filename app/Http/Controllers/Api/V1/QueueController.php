<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Services\S3MultipartService;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

class QueueController extends Controller
{
    /**
     * This application runs exactly one queue worker. More than one is
     * always a misconfiguration (duplicate starts or an external
     * supervisor scaling up), never a setting to honour.
     */
    private const EXPECTED_WORKERS = 1;

    /**
     * Time a worker gets to finish its current job before it is killed.
     */
    private const STOP_GRACE_SECONDS = 5.0;

    /**
     * A reserved job older than this is stuck: the longest job timeout in
     * the app is 300s, so nothing legitimate stays reserved this long.
     */
    private const STUCK_JOB_MINUTES = 10;

    /**
     * An in-progress attachment with no update for this long is stuck,
     * mirroring the upload watchdog's abandonment window.
     */
    private const STUCK_ATTACHMENT_MINUTES = 15;

    public function status(Request $request): JsonResponse
    {
        $this->assertQueueManager($request);

        $workers = $this->workerProcesses();
        $connection = (string) config('queue.default');

        $pendingJobs = $connection === 'database' && Schema::hasTable('jobs')
            ? DB::table((string) config('queue.connections.database.table', 'jobs'))->count()
            : null;

        $failedJobs = Schema::hasTable('failed_jobs')
            ? DB::table('failed_jobs')->count()
            : null;

        $lastRestart = Cache::get('illuminate:queue:restart');

        return response()->json([
            'data' => [
                'running' => $workers !== [],
                'workers' => count($workers),
                'expected_workers' => self::EXPECTED_WORKERS,
                'workers_ok' => count($workers) === self::EXPECTED_WORKERS,
                'connection' => $connection,
                'pending_jobs' => $pendingJobs,
                'reserved_jobs' => $connection === 'database' ? count($this->reservedJobs()) : null,
                'failed_jobs' => $failedJobs,
                'last_restart_at' => $lastRestart !== null
                    ? Carbon::createFromTimestamp((int) $lastRestart)->toIso8601String()
                    : null,
                'checked_at' => now()->toIso8601String(),
            ],
        ]);
    }

    public function listWorkers(Request $request): JsonResponse
    {
        $this->assertQueueManager($request);

        return response()->json([
            'data' => [
                'workers' => $this->workerProcesses(),
                'reserved_jobs' => $this->reservedJobs(),
                'stuck_attachments' => array_map(
                    fn (array $stuck): array => $this->stuckAttachmentPayload($stuck),
                    $this->stuckAttachments(),
                ),
            ],
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $this->assertQueueManager($request);

        $lock = $this->acquireStartLock();
        if ($lock === null) {
            return response()->json(['message' => 'A worker start/restart is already in progress.'], 409);
        }

        try {
            $current = $this->workerProcessIds();

            if ($current !== []) {
                return response()->json([
                    'message' => 'Queue worker is already running. Stop it first or use restart.',
                    'workers' => count($current),
                ], 409);
            }

            $result = $this->launchOneWorker();

            if (! $result['started']) {
                return response()->json(['message' => $result['error']], 500);
            }

            return response()->json([
                'message' => 'Queue worker started',
                'pid' => $result['pid'],
                'workers' => count($this->workerProcessIds()),
            ]);
        } finally {
            $lock->release();
        }
    }

    public function restart(Request $request): JsonResponse
    {
        $this->assertQueueManager($request);

        $lock = $this->acquireStartLock();
        if ($lock === null) {
            return response()->json(['message' => 'A worker start/restart is already in progress.'], 409);
        }

        try {
            $stopped = $this->stopAllWorkers();
            $result = $this->launchOneWorker();

            if (! $result['started']) {
                return response()->json([
                    'message' => $result['error'],
                    'stopped' => $stopped['stopped'],
                    'forced' => $stopped['forced'],
                ], 500);
            }

            return response()->json([
                'message' => 'Queue worker restarted',
                'pid' => $result['pid'],
                'workers' => count($this->workerProcessIds()),
                'stopped' => $stopped['stopped'],
                'forced' => $stopped['forced'],
            ]);
        } finally {
            $lock->release();
        }
    }

    public function stop(Request $request): JsonResponse
    {
        $this->assertQueueManager($request);

        if ($this->workerProcessIds() === []) {
            return response()->json(['message' => 'No queue worker is running', 'stopped' => 0]);
        }

        $stopped = $this->stopAllWorkers();

        return response()->json([
            'message' => 'Queue worker stopped',
            'stopped' => $stopped['stopped'],
            'forced' => $stopped['forced'],
        ]);
    }

    public function killWorker(Request $request, int $pid): JsonResponse
    {
        $this->assertQueueManager($request);

        if (! $this->isWorkerProcess($pid)) {
            return response()->json(['message' => 'That is not a queue worker process.'], 422);
        }

        $this->signalProcess($pid, 'TERM');

        $survivors = $this->waitForExit([$pid], self::STOP_GRACE_SECONDS);

        foreach ($survivors as $survivor) {
            $this->signalProcess($survivor, 'KILL');
        }

        if ($survivors !== []) {
            $this->waitForExit($survivors, 1.0);
        }

        return response()->json([
            'message' => 'Worker stopped',
            'pid' => $pid,
            'forced' => $survivors !== [],
        ]);
    }

    /**
     * Reset every stuck in-progress attachment, stop all workers and
     * start exactly one fresh worker. Reset attachments return to the
     * plain uploading state: their queued jobs are deleted, any S3
     * multipart upload is aborted and staged temp chunks are cleared,
     * so the owning browser re-sends the file from scratch (its local
     * copy still exists) instead of resuming a wedged transfer.
     */
    public function restartStuck(Request $request): JsonResponse
    {
        $this->assertQueueManager($request);

        $lock = $this->acquireStartLock();
        if ($lock === null) {
            return response()->json(['message' => 'A worker start/restart is already in progress.'], 409);
        }

        try {
            $resetIds = [];

            foreach ($this->stuckAttachments() as $stuck) {
                $this->resetAttachmentFresh($stuck['attachment']);
                $resetIds[] = $stuck['attachment']->id;
            }

            $stopped = $this->stopAllWorkers();
            $result = $this->launchOneWorker();

            if (! $result['started']) {
                return response()->json([
                    'message' => $result['error'],
                    'reset_attachments' => $resetIds,
                    'stopped' => $stopped['stopped'],
                    'forced' => $stopped['forced'],
                ], 500);
            }

            return response()->json([
                'message' => 'Stuck attachments reset and a fresh worker started.',
                'reset_attachments' => $resetIds,
                'stopped' => $stopped['stopped'],
                'forced' => $stopped['forced'],
                'pid' => $result['pid'],
                'workers' => count($this->workerProcessIds()),
            ]);
        } finally {
            $lock->release();
        }
    }

    public function resetStuckAttachments(Request $request): JsonResponse
    {
        $this->assertQueueManager($request);

        $resetIds = [];

        foreach ($this->stuckAttachments() as $stuck) {
            $this->resetAttachmentFresh($stuck['attachment']);
            $resetIds[] = $stuck['attachment']->id;
        }

        return response()->json([
            'message' => 'Stuck attachments reset.',
            'reset_attachments' => $resetIds,
        ]);
    }

    public function restartAttachment(Request $request, Attachment $attachment): JsonResponse
    {
        $this->assertQueueManager($request);

        if (in_array($attachment->derivedStatus(), [Attachment::STATUS_READY, Attachment::STATUS_FAILED], true)) {
            return response()->json(['message' => 'Attachment is not in progress.'], 409);
        }

        $deletedJobs = $this->resetAttachmentFresh($attachment);

        return response()->json([
            'message' => 'Attachment reset.',
            'attachment_id' => $attachment->id,
            'deleted_jobs' => $deletedJobs,
            'status' => $attachment->fresh()?->derivedStatus(),
        ]);
    }

    public function flushFailed(Request $request): JsonResponse
    {
        $this->assertQueueManager($request);

        Artisan::call('queue:flush');

        return response()->json(['message' => 'Failed jobs cleared']);
    }

    private function assertQueueManager(Request $request): void
    {
        abort_unless($request->user()?->hasPermission('queue.restart') ?? false, 403);
    }

    /**
     * Serialise worker starts: without a lock, two near-simultaneous
     * start requests both pass the "not running" check and spawn
     * duplicate workers.
     */
    private function acquireStartLock(): ?Lock
    {
        $lock = Cache::lock('queue-worker-start', 15);

        return $lock->acquire() ? $lock : null;
    }

    /**
     * Start the one expected worker. Callers hold the start lock and
     * have already handled the already-running case.
     *
     * @return array{started: bool, pid: ?int, error: ?string}
     */
    private function launchOneWorker(): array
    {
        if (! function_exists('exec')) {
            return ['started' => false, 'pid' => null, 'error' => 'The exec function is disabled on this server'];
        }

        $logPath = storage_path('logs/queue-worker.log');

        $command = sprintf(
            'nohup %s %s queue:work --sleep=3 --tries=3 --timeout=310 --max-time=1800 --memory=256 >> %s 2>&1 < /dev/null & echo $!',
            escapeshellarg($this->phpBinary()),
            escapeshellarg(base_path('artisan')),
            escapeshellarg($logPath),
        );

        $output = [];
        exec($command, $output);
        $pid = (int) trim(implode("\n", $output));

        usleep(400_000);

        if ($this->workerProcessIds() === []) {
            return [
                'started' => false,
                'pid' => null,
                'error' => 'Queue worker failed to start. Check storage/logs/queue-worker.log',
            ];
        }

        return ['started' => true, 'pid' => $pid > 0 ? $pid : null, 'error' => null];
    }

    /**
     * Terminate every worker process, escalating to SIGKILL for the
     * ones that ignore SIGTERM past the grace period.
     *
     * @return array{stopped: int, forced: int}
     */
    private function stopAllWorkers(): array
    {
        $pids = $this->workerProcessIds();

        if ($pids === []) {
            return ['stopped' => 0, 'forced' => 0];
        }

        foreach ($pids as $pid) {
            $this->signalProcess($pid, 'TERM');
        }

        $survivors = $this->waitForExit($pids, self::STOP_GRACE_SECONDS);

        foreach ($survivors as $pid) {
            $this->signalProcess($pid, 'KILL');
        }

        if ($survivors !== []) {
            $this->waitForExit($survivors, 1.0);
        }

        return ['stopped' => count($pids), 'forced' => count($survivors)];
    }

    /**
     * Reset one in-progress attachment to a clean uploading state and
     * return how many of its queued jobs were deleted. Live workers
     * are not touched; a worker mid-job for this attachment finishes
     * or times out, and its writes are harmless because the row it
     * acts on has been reset (part jobs re-check state on handle).
     */
    private function resetAttachmentFresh(Attachment $attachment): int
    {
        $deletedJobs = $this->deleteAttachmentJobs($attachment->id);

        if ($attachment->s3_upload_id) {
            try {
                app(S3MultipartService::class)->abortUpload($attachment->file, (string) $attachment->s3_upload_id);
            } catch (Throwable $exception) {
                Log::warning('Failed to abort multipart upload while resetting attachment: '.$exception->getMessage(), [
                    'attachment_id' => $attachment->id,
                ]);
            }
        }

        try {
            Storage::disk(Attachment::disk())->delete($attachment->file);
        } catch (Throwable) {
            // Best effort: an incomplete multipart upload has no object.
        }

        Storage::disk('local')->deleteDirectory('attachment-uploads/'.$attachment->id);

        $attachment->update([
            's3_upload_id' => null,
            'handoff_completed_at' => null,
            'upload_progress' => 0,
            'failure_reason' => null,
            'verified_at' => null,
        ]);

        return $deletedJobs;
    }

    /**
     * Delete queued/reserved jobs belonging to one attachment. Job
     * payloads are JSON wrapping a serialized command, so candidates
     * are narrowed with LIKE and then confirmed by decoding.
     */
    private function deleteAttachmentJobs(int $attachmentId): int
    {
        if (! Schema::hasTable('jobs')) {
            return 0;
        }

        $candidateIds = [];

        $rows = DB::table('jobs')
            ->where('payload', 'like', '%attachmentId%')
            ->orWhere('payload', 'like', '%VerifyAttachmentJob%')
            ->get(['id', 'payload']);

        foreach ($rows as $row) {
            if ($this->attachmentIdFromPayload((string) $row->payload) === $attachmentId) {
                $candidateIds[] = (int) $row->id;
            }
        }

        if ($candidateIds === []) {
            return 0;
        }

        return DB::table('jobs')->whereIn('id', $candidateIds)->delete();
    }

    /**
     * The attachment a job payload belongs to, if any. Part/complete/
     * watchdog jobs carry a plain attachmentId property; the verify
     * job carries the serialized Attachment model instead.
     */
    private function attachmentIdFromPayload(string $payload): ?int
    {
        $decoded = json_decode($payload, true);
        $command = is_array($decoded) ? (string) ($decoded['data']['command'] ?? '') : $payload;

        if (preg_match('/s:13:"attachmentId";i:(\d+);/', $command, $matches)) {
            return (int) $matches[1];
        }

        $modelPosition = strpos($command, 'App\Models\Attachment');

        if ($modelPosition !== false
            && preg_match('/s:2:"id";i:(\d+);/', substr($command, $modelPosition), $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * Jobs currently reserved by a worker (database driver). Laravel
     * does not record which worker process holds a job, so reserved
     * jobs are reported on their own instead of being attributed to
     * a guessed PID.
     *
     * @return array<int, array{id: int, queue: string, job: ?string, attempts: int, reserved_at: ?string, age_seconds: int, stuck: bool, attachment_id: ?int, attachment_description: ?string}>
     */
    private function reservedJobs(): array
    {
        if ((string) config('queue.default') !== 'database' || ! Schema::hasTable('jobs')) {
            return [];
        }

        $rows = DB::table('jobs')
            ->whereNotNull('reserved_at')
            ->orderBy('reserved_at')
            ->limit(100)
            ->get(['id', 'queue', 'payload', 'attempts', 'reserved_at']);

        $now = now()->timestamp;
        $jobs = [];

        foreach ($rows as $row) {
            $decoded = json_decode((string) $row->payload, true);
            $data = is_array($decoded) && is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
            $displayName = isset($data['displayName']) ? (string) $data['displayName'] : null;
            $attachmentId = $this->attachmentIdFromPayload((string) $row->payload);
            $ageSeconds = max(0, $now - (int) $row->reserved_at);

            $jobs[] = [
                'id' => (int) $row->id,
                'queue' => (string) $row->queue,
                'job' => $displayName !== null ? Str::afterLast($displayName, '\\') : null,
                'attempts' => (int) $row->attempts,
                'reserved_at' => Carbon::createFromTimestamp((int) $row->reserved_at)->toIso8601String(),
                'age_seconds' => $ageSeconds,
                'stuck' => $ageSeconds > self::STUCK_JOB_MINUTES * 60,
                'attachment_id' => $attachmentId,
                'attachment_description' => $attachmentId !== null
                    ? Attachment::query()->find($attachmentId)?->description
                    : null,
            ];
        }

        return $jobs;
    }

    /**
     * In-progress attachments that are stuck: untouched for the
     * watchdog window, or referenced by a long-reserved job.
     *
     * @return array<int, array{attachment: Attachment, reason: string, reserved_job_id: ?int}>
     */
    private function stuckAttachments(): array
    {
        $byId = [];

        $stale = Attachment::query()
            ->with('correspondence:id,subject')
            ->whereNull('verified_at')
            ->whereNull('failure_reason')
            ->where('updated_at', '<', now()->subMinutes(self::STUCK_ATTACHMENT_MINUTES))
            ->get();

        foreach ($stale as $attachment) {
            $byId[$attachment->id] = [
                'attachment' => $attachment,
                'reason' => 'stale',
                'reserved_job_id' => null,
            ];
        }

        foreach ($this->reservedJobs() as $job) {
            if (! $job['stuck'] || $job['attachment_id'] === null || isset($byId[$job['attachment_id']])) {
                continue;
            }

            $attachment = Attachment::query()
                ->with('correspondence:id,subject')
                ->find($job['attachment_id']);

            if ($attachment === null
                || $attachment->verified_at !== null
                || $attachment->failure_reason !== null) {
                continue;
            }

            $byId[$attachment->id] = [
                'attachment' => $attachment,
                'reason' => 'reserved_job',
                'reserved_job_id' => $job['id'],
            ];
        }

        return array_values($byId);
    }

    /**
     * @param  array{attachment: Attachment, reason: string, reserved_job_id: ?int}  $stuck
     * @return array<string, mixed>
     */
    private function stuckAttachmentPayload(array $stuck): array
    {
        $attachment = $stuck['attachment'];

        return [
            'id' => $attachment->id,
            'description' => $attachment->description,
            'original_name' => $attachment->original_name,
            'extension' => $attachment->extension,
            'size_bytes' => $attachment->size_bytes,
            'status' => $attachment->derivedStatus(),
            'upload_progress' => (int) $attachment->upload_progress,
            'correspondence_id' => $attachment->correspondence_id,
            'correspondence_subject' => $attachment->correspondence?->subject,
            'updated_at' => $attachment->updated_at?->toIso8601String(),
            'age_minutes' => $attachment->updated_at !== null
                ? (int) $attachment->updated_at->diffInMinutes(now())
                : null,
            'reason' => $stuck['reason'],
            'reserved_job_id' => $stuck['reserved_job_id'],
        ];
    }

    /**
     * The PHP CLI binary used to start the worker. Under FPM or CGI the
     * running binary cannot run Artisan, so fall back to the CLI binary.
     */
    private function phpBinary(): string
    {
        $binary = PHP_BINARY;
        $name = basename($binary);

        if (str_contains($name, 'fpm') || str_contains($name, 'cgi')) {
            $candidate = PHP_BINDIR.DIRECTORY_SEPARATOR.'php';

            return is_executable($candidate) ? $candidate : 'php';
        }

        return $binary !== '' ? $binary : 'php';
    }

    private function signalProcess(int $pid, string $signal): bool
    {
        try {
            $process = new Process(['kill', '-'.$signal, (string) $pid]);
            $process->run();

            return $process->isSuccessful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Wait for the given processes to exit, and return the ones that are
     * still alive when the timeout ends.
     *
     * @param  array<int, int>  $pids
     * @return array<int, int>
     */
    private function waitForExit(array $pids, float $seconds): array
    {
        $deadline = microtime(true) + $seconds;
        $remaining = $pids;

        while ($remaining !== [] && microtime(true) < $deadline) {
            usleep(200_000);
            $remaining = array_values(array_intersect($remaining, $this->workerProcessIds()));
        }

        return $remaining;
    }

    /**
     * Every queue worker process belonging to THIS application, with
     * the command line. The server may host other Laravel apps; their
     * workers must never be counted, stopped or killed from here.
     *
     * @return array<int, array{pid: int, command: string, started_at: ?string}>
     */
    private function workerProcesses(): array
    {
        $workers = [];

        foreach ($this->processLines() as $line) {
            if (! preg_match('/^(\d+)\s+(.*)$/', $line, $matches)) {
                continue;
            }

            $pid = (int) $matches[1];
            $command = $matches[2];

            if (! preg_match('/artisan[\'"]?\s+[\'"]?queue:(work|listen|horizon)/', $command)) {
                continue;
            }

            if (! $this->isThisAppWorker($pid, $command)) {
                continue;
            }

            $workers[] = [
                'pid' => $pid,
                'command' => Str::limit($command, 160),
                'started_at' => $this->startedAt($pid),
            ];
        }

        return $workers;
    }

    /**
     * Whether a queue-like process belongs to this application. Our
     * own launcher always passes the absolute artisan path, so that
     * alone identifies our workers on any OS. Workers started by an
     * external supervisor may use a relative `artisan` path, in which
     * case the process working directory (Linux /proc) must be this
     * application's root. Anything else is treated as foreign and
     * left strictly alone.
     */
    private function isThisAppWorker(int $pid, string $command): bool
    {
        $localArtisan = base_path('artisan');

        // Containment first: app paths may contain spaces, which makes
        // tokenising the command line unreliable.
        if (str_contains($command, $localArtisan)) {
            return true;
        }

        // An absolute artisan path that is not ours (including a
        // symlink to another app's artisan) is a foreign worker.
        if (preg_match('#(/[^\s\'"]+/artisan)(?:\s|$)#', $command, $matches)) {
            $candidate = realpath($matches[1]);
            $local = realpath($localArtisan);

            return $candidate !== false && $local !== false && $candidate === $local;
        }

        $cwdLink = '/proc/'.$pid.'/cwd';

        if (is_link($cwdLink)) {
            $cwd = readlink($cwdLink);

            if ($cwd !== false && $cwd !== '') {
                $local = (string) (realpath(base_path()) ?: base_path());
                $actual = (string) (realpath($cwd) ?: $cwd);

                return rtrim($actual, '/') === rtrim($local, '/');
            }
        }

        return false;
    }

    /**
     * @return array<int, int>
     */
    private function workerProcessIds(): array
    {
        return array_map(static fn (array $worker): int => $worker['pid'], $this->workerProcesses());
    }

    private function isWorkerProcess(int $pid): bool
    {
        return in_array($pid, $this->workerProcessIds(), true);
    }

    /**
     * @return array<int, string>
     */
    private function processLines(): array
    {
        try {
            $process = new Process(['ps', '-eo', 'pid,args']);
            $process->run();

            if (! $process->isSuccessful()) {
                return [];
            }

            return array_map('trim', explode("\n", trim($process->getOutput())));
        } catch (Throwable) {
            return [];
        }
    }

    private function startedAt(int $pid): ?string
    {
        try {
            $process = new Process(['ps', '-o', 'lstart=', '-p', (string) $pid]);
            $process->run();

            if (! $process->isSuccessful()) {
                return null;
            }

            $started = trim((string) $process->getOutput());

            return $started !== '' ? Carbon::parse($started)->toIso8601String() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
