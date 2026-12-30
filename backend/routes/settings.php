<?php

use App\Http\Controllers\EmailUnsubscribeController;
use App\Http\Controllers\Settings\DataSaverController;
use App\Http\Controllers\Settings\EmailChoicesController;
use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\ProfileController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('auth')->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('settings/password', [PasswordController::class, 'update'])->name('password.update');

    Route::get('settings/appearance', function () {
        return Inertia::render('settings/appearance');
    })->name('appearance');

    // Data saver (decisions.md 2026-12-30): the account's own choice, also set on My passport.
    Route::patch('settings/data-saver', [DataSaverController::class, 'update'])
        ->middleware('throttle:data-saver')->name('data-saver.update');

    // Bell emails (decisions.md 2026-12-30): which bells are also emailed to the account.
    Route::get('settings/emails', [EmailChoicesController::class, 'edit'])->name('emails.edit');
    Route::patch('settings/emails', [EmailChoicesController::class, 'update'])
        ->middleware('throttle:email-choices')->name('emails.update');
});

// The bell emails' unsubscribe link: signed (checked by the controller), no sign-in; the POST is also the mail apps'
// one-click unsubscribe (RFC 8058, no CSRF token: bootstrap/app.php).
Route::get('emails/unsubscribe/{user}/{kind}', [EmailUnsubscribeController::class, 'show'])
    ->whereNumber('user')->whereIn('kind', ['updates', 'messages'])
    ->middleware('throttle:email-unsubscribe')->name('emails.unsubscribe');
Route::post('emails/unsubscribe/{user}/{kind}', [EmailUnsubscribeController::class, 'store'])
    ->whereNumber('user')->whereIn('kind', ['updates', 'messages'])
    ->middleware('throttle:email-unsubscribe')->name('emails.unsubscribe.store');
