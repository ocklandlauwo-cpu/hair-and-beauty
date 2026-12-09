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
Schedule::command('sms:send-summaries')->everyMinute()->withoutOverlapping();
