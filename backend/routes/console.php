<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The weekly/monthly email reports (reports:send-weekly, reports:send-monthly) are kept as
// commands but not scheduled: they never ran in production and stay off (SMS project).

// SMS sales summaries: due from 07:00 Africa/Dar_es_Salaam; every run catches up the latest period.
// The overlap lock expires after 5 minutes (not the default 24 h), so a killed run cannot block
// the next ones for a day; the unique index on claimed summaries already prevents double sends.
Schedule::command('sms:send-summaries')->everyMinute()->withoutOverlapping(5);

// Stationery customer orders: automatic debt reminder SMS at 09:00 Africa/Dar_es_Salaam (P3-1).
Schedule::command('orders:send-debt-reminders')->dailyAt('09:00')->timezone('Africa/Dar_es_Salaam')->withoutOverlapping(30);

// Hardening: close "log in as" logs whose token expired and delete expired staff and driver tokens.
Schedule::command('auth:prune-sessions')->hourly()->withoutOverlapping(10);
