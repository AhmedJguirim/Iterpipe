<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Hourly: each command only handles the organizations where it is the configured hour in their own timezone.
Schedule::command('tasks:send-reminders')->hourly();
Schedule::command('tasks:send-digest')
    ->hourly()
    ->when(fn (): bool => (bool) config('tasks.notifications.daily_digest_enabled', true));

Schedule::command('segments:sync --frequency=hourly')->hourly()->withoutOverlapping();
// Every hour, for the organizations whose day just started in their timezone (or whose midnight was skipped by a DST change).
Schedule::command('segments:sync --frequency=daily --local-hour=0')->hourlyAt(5)->withoutOverlapping();

// Safety net: re-syncs every published segment weekly, so a write that skipped model events can't leave segments wrong forever.
Schedule::command('segments:sync')->weeklyOn(0, '03:30')->withoutOverlapping();

Schedule::command('custom-fields:report-duplicates')->dailyAt('02:00')->withoutOverlapping();

Schedule::command('exports:prune')->dailyAt('03:00')->withoutOverlapping();

// Nightly cleanup: abandoned uploads and old failed-rows files, old failed jobs and batches, expired password-reset tokens, old read notifications and finished invitations.
Schedule::command('uploads:prune')->dailyAt('03:10')->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=168')->dailyAt('03:15');
Schedule::command('queue:prune-batches --hours=48 --unfinished=168 --cancelled=168')->dailyAt('03:15');
Schedule::command('auth:clear-resets')->dailyAt('03:15');
Schedule::command('records:prune')->dailyAt('03:20')->withoutOverlapping();

// Removes for good the organizations their owner deleted more than 30 days ago, with their files and logo.
Schedule::command('organizations:purge')->dailyAt('03:25')->withoutOverlapping();

// Hourly: makes the draft invoices due today in each organization's timezone, which also catches up after a stop.
Schedule::command('invoices:generate-recurring')->hourlyAt(10)->withoutOverlapping(60);

Schedule::command('horizon:snapshot')->everyFiveMinutes();

// Mails the app owner when yesterday's security log shows too many failed sign-ins or any lockout (toggle checked in the command).
Schedule::command('security:alert-owner')->dailyAt('00:20')->withoutOverlapping();

// Mails the app owner when the disk that holds storage/ runs low on free space (toggle and levels checked in the command).
// No withoutOverlapping(): its lock is a Redis write, and a full disk can make Redis refuse writes, which would stop this alert (SEC-75).
Schedule::command('security:check-disk')->hourlyAt(40);
// Mails the app owner once a UTC day when a mail budget reaches 80% (no withoutOverlapping(): the daily slot is an atomic Cache::add).
Schedule::command('mail:check-budget')->everyFiveMinutes();
