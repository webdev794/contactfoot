<?php

use App\Services\DemoDates;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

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
