<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\V1\QueueController;
use ReflectionMethod;
use Tests\TestCase;

class QueueWorkerScopeTest extends TestCase
{
    public function test_absolute_artisan_path_of_this_app_is_own_worker(): void
    {
        $this->assertTrue($this->isThisAppWorker(
            getmypid(),
            'php '.base_path('artisan').' queue:work --sleep=3 --tries=3',
        ));
    }

    public function test_absolute_artisan_path_of_another_app_is_foreign(): void
    {
        $this->assertFalse($this->isThisAppWorker(
            getmypid(),
            'php /home/other-app/public_html/artisan queue:work --sleep=3',
        ));
    }

    public function test_relative_artisan_path_matches_by_working_directory(): void
    {
        $cwdLink = '/proc/'.getmypid().'/cwd';

        if (! is_link($cwdLink)) {
            $this->markTestSkipped('Process working directories (/proc) are only available on Linux.');
        }

        $this->assertTrue($this->isThisAppWorker(
            getmypid(),
            'php artisan queue:work --sleep=3',
        ));
    }

    private function isThisAppWorker(int $pid, string $command): bool
    {
        $method = new ReflectionMethod(QueueController::class, 'isThisAppWorker');
        $method->setAccessible(true);

        return (bool) $method->invoke(new QueueController, $pid, $command);
    }
}
