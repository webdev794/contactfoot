<?php

use App\Http\Controllers\Api\HomeController;
use Illuminate\Support\Facades\Route;

/*
 * JSON API for the phone app (mobile/, Expo). Prefix /api (under the site's subfolder on the test server:
 * https://testcaresortwork.co.in/ContactFoot/api/...), "api" middleware group: stateless, no session or cookies.
 * Part 1 (2026-12-24): public data for a guest only; sign-in (Sanctum tokens) comes with part 2.
 * Cross-origin calls (the app running in a browser, Expo web) get CORS headers from Laravel's default config (api/*).
 */
Route::prefix('v1')->name('api.')->group(function () {
    // The Home screen's hero numbers, the same as the website's Home (OfferBoard::heroStats).
    Route::get('home', HomeController::class)->middleware('throttle:api-home')->name('home');
});
