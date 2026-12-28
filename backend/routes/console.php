<?php

use App\Services\DemoDates;
use App\Services\TrialDayReminders;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Test site only (B57): moves the demo deadlines (offers, virtual trials, scholarships) back to months ahead.
// Demo rows only; refused when APP_ENV is production; safe to run again. /_deploy runs it after db:seed.
Artisan::command('demo:refresh-dates', function () {
    if (! DemoDates::allowed()) {
        $this->error('Refused: demo dates are refreshed only on the test site (APP_ENV is production). Nothing changed.');

        return 1;
    }
    foreach (DemoDates::refresh() as $line) {
        $this->line($line);
    }

    return 0;
})->purpose('Test site only: keep the demo offers, virtual trials and scholarships open for months');

// Trial days part 2 (decisions.md 2026-12-28): the reminder bell the day before each event to every registered player and
// their consented guardians. Run by the host's cron (`* * * * * php artisan schedule:run`, shared hosting: no worker);
// hourly, so a missed hour or a late registration is caught by the next run; never two reminders for one registration.
Artisan::command('trial-days:remind', function () {
    $this->line('Trial day reminders sent: '.TrialDayReminders::send());

    return 0;
})->purpose('Send the trial day reminders due today (the day before each event); safe to run again');

Schedule::command('trial-days:remind')->hourly();
