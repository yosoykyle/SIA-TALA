<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('enrollment:release-expired-reservations')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('enrollment:dispatch-window-notifications')
    ->dailyAt('08:00')
    ->timezone(config('app.display_timezone', 'Asia/Manila'))
    ->withoutOverlapping();

Schedule::command('grades:mark-late-rosters')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command('grades:notify-grade-entry-open')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('grades:lapse-overdue-inc')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('scheduling:reconcile-stale-runs')
    ->everyTenMinutes()
    ->withoutOverlapping();

Schedule::command('notifications:prune-read')
    ->dailyAt('02:30')
    ->timezone(config('app.display_timezone', 'Asia/Manila'))
    ->withoutOverlapping();
