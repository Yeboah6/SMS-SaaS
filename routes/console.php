<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Subscription engine (Phase 6). Production needs the scheduler: * * * * * php artisan schedule:run
Schedule::command('subscriptions:process')->hourly()->withoutOverlapping(60)->onOneServer();
Schedule::command('subscriptions:allocate-sms')->dailyAt('01:30')->withoutOverlapping(60)->onOneServer();
Schedule::command('payments:process')->everyFifteenMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('onboarding:process')->dailyAt('08:00')->withoutOverlapping(60)->onOneServer();
// Phase 11: re-verify open online school-fee checkouts (school money, kept apart from the SaaS payments above).
Schedule::command('school-fees:process')->everyFifteenMinutes()->withoutOverlapping(30)->onOneServer();
// Phase 12: publish scheduled school announcements when they are due (each inside its own school).
Schedule::command('announcements:publish-due')->everyMinute()->withoutOverlapping(10)->onOneServer();
// Phase 13: retry lost SMS jobs, close interrupted sends, check delivery reports.
Schedule::command('sms:process')->everyTenMinutes()->withoutOverlapping(30)->onOneServer();
