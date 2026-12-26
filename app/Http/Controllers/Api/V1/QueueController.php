<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

class QueueController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasPermission('queue.restart') ?? false, 403);

        $workers = $this->workerProcessIds();
        $connection = (string) config('queue.default');

        $pendingJobs = $connection === 'database'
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
                'connection' => $connection,
                'pending_jobs' => $pendingJobs,
                'failed_jobs' => $failedJobs,
                'last_restart_at' => $lastRestart !== null
                    ? Carbon::createFromTimestamp((int) $lastRestart)->toIso8601String()
                    : null,
                'checked_at' => now()->toIso8601String(),
            ],
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasPermission('queue.restart') ?? false, 403);

        if ($this->workerProcessIds() !== []) {
            return response()->json(['message' => 'Queue worker is already running'], 409);
        }

        if (! function_exists('exec')) {
            return response()->json(['message' => 'The exec function is disabled on this server'], 500);
        }

        $logPath = storage_path('logs/queue-worker.log');

        $command = sprintf(
            'nohup %s %s queue:work --sleep=3 --tries=3 >> %s 2>&1 < /dev/null & echo $!',
            escapeshellarg($this->phpBinary()),
            escapeshellarg(base_path('artisan')),
            escapeshellarg($logPath),
        );

        $output = [];
        exec($command, $output);
        $pid = (int) trim(implode("\n", $output));

        usleep(400_000);

        if ($this->workerProcessIds() === []) {
            return response()->json(['message' => 'Queue worker failed to start. Check storage/logs/queue-worker.log'], 500);
        }

        return response()->json([
            'message' => 'Queue worker started',
            'pid' => $pid > 0 ? $pid : null,
        ]);
    }

    public function flushFailed(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasPermission('queue.restart') ?? false, 403);

        Artisan::call('queue:flush');

        return response()->json(['message' => 'Failed jobs cleared']);
    }

    public function stop(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasPermission('queue.restart') ?? false, 403);

        $pids = $this->workerProcessIds();

        if ($pids === []) {
            return response()->json(['message' => 'No queue worker is running', 'stopped' => 0]);
        }

        foreach ($pids as $pid) {
            $this->signalProcess($pid, 'TERM');
        }

        // A worker only exits after its current job, and a large upload
        // job can run for minutes. Wait briefly, then force-kill leftovers.
        $survivors = $this->waitForExit($pids, 3.0);

        foreach ($survivors as $pid) {
            $this->signalProcess($pid, 'KILL');
        }

        if ($survivors !== []) {
            $this->waitForExit($survivors, 1.0);
        }

        return response()->json([
            'message' => 'Queue worker stopped',
            'stopped' => count($pids),
            'forced' => count($survivors),
        ]);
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
        } catch (\Throwable) {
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
     * The process IDs of the queue workers running on this server.
     *
     * @return array<int, int>
     */
    private function workerProcessIds(): array
    {
        $commands = [
            ['pgrep', '-f', 'artisan.*(queue:work|queue:listen|horizon)'],
            ['ps', '-eo', 'pid,command'],
        ];

        foreach ($commands as $command) {
            try {
                $process = new Process($command);
                $process->run();
            } catch (\Throwable) {
                continue;
            }

            if (! $process->isSuccessful()) {
                continue;
            }

            $ids = [];

            foreach (explode("\n", trim($process->getOutput())) as $line) {
                $line = trim($line);

                if ($line === '') {
                    continue;
                }

                if ($command[0] === 'pgrep') {
                    if (ctype_digit($line)) {
                        $ids[] = (int) $line;
                    }
                } elseif (preg_match('/^(\d+)\s+.*artisan[\'"]?\s+[\'"]?(queue:work|queue:listen|horizon)/', $line, $matches) === 1) {
                    $ids[] = (int) $matches[1];
                }
            }

            return array_values(array_unique($ids));
        }

        return [];
    }
}
