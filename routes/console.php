<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Sweep multipart uploads abandoned mid-transfer (closed tab, lost
// connection) so they never linger as phantom attachments.
Schedule::command('attachments:cleanup-stale')->hourly();
