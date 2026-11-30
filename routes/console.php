<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('catalog:sync-b2b')
    ->dailyAt('02:00')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(60);

Schedule::command('fulfilment:sweep-b2b-pushes')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

Schedule::command('shipping:poll-tracking')
    ->everyFifteenMinutes()
    ->withoutOverlapping(15);

// cPanel has no long-running worker: drain the database queue (order emails,
// B2B pushes, Zoho address sync) from the scheduler every minute.
Schedule::command('queue:work --stop-when-empty --max-time=55')
    ->everyMinute()
    ->withoutOverlapping(5);
