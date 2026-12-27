<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Jobs\CheckOverdueMissions;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('missions:check-unacknowledged')->name('missions:check-unacknowledged')->everyMinute()->withoutOverlapping();
Schedule::command('missions:send-acknowledgement-reminders')->name('missions:send-acknowledgement-reminders')->everyMinute()->withoutOverlapping();
Schedule::job(new CheckOverdueMissions())->dailyAt('00:05')->name('missions:check-overdue')->withoutOverlapping();
Schedule::command('civic-xp:monthly-reset')->monthlyOn(1, '00:01')->name('civic-xp:monthly-reset')->withoutOverlapping();