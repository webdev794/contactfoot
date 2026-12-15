<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\CareerController;
use App\Http\Controllers\ComingSoonController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfferActionsController;
use App\Http\Controllers\OpportunitiesController;
use App\Http\Controllers\PassportController;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

// The starter kit's dashboard is replaced by the Home page.
// (Not Route::redirect('dashboard', '/'): that sends "/" as is, i.e. to the domain root, out of a subfolder install.)
Route::get('dashboard', fn () => redirect()->route('home'))->name('dashboard');

// Opportunities: the offers board (filters are query params) and the signed-in actions on an offer.
Route::get('opportunities', OpportunitiesController::class)->name('opportunities');
Route::middleware('auth')->prefix('opportunities/{offer}')->name('offers.')->group(function () {
    Route::post('save', [OfferActionsController::class, 'save'])->name('save');
    Route::delete('save', [OfferActionsController::class, 'unsave'])->name('unsave');
    Route::post('apply', [OfferActionsController::class, 'apply'])->middleware('throttle:20,1')->name('apply');
    Route::post('report', [OfferActionsController::class, 'report'])->name('report');
});

// My space › My passport: everyone may open the page (guests and other roles get a message); only
// players and coaches save, and only their own passport.
Route::get('passport', [PassportController::class, 'show'])->name('passport');
Route::middleware(['auth', 'throttle:30,1'])->group(function () {
    Route::put('passport', [PassportController::class, 'update'])->name('passport.update');
    Route::patch('passport/countries', [PassportController::class, 'updateCountries'])->name('passport.countries');
});

// My space › My career: everyone may open the page (guests, coaches and other roles get a message);
// only players change entries, and only their own (CareerEntryPolicy).
Route::get('career', [CareerController::class, 'show'])->name('career');
Route::middleware(['auth', 'throttle:30,1'])->prefix('career')->name('career.')->group(function () {
    Route::post('/', [CareerController::class, 'store'])->name('store');
    Route::put('{entry}', [CareerController::class, 'update'])->name('update');
    Route::delete('{entry}', [CareerController::class, 'destroy'])->name('destroy');
    Route::post('{entry}/check', [CareerController::class, 'requestCheck'])->name('check');
});

Route::post('locale', [LocaleController::class, 'update'])->name('locale.update');

Route::middleware('auth')->group(function () {
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::get('account/export', [AccountController::class, 'export'])->middleware('throttle:10,1')->name('account.export');
});

// Menu pages, generated from packages/shared/src/nav.ts (see vite.config.js). Pages that are not
// built yet show the "Coming soon" page; built pages get their own route above.
$pages = json_decode(file_get_contents(__DIR__.'/pages.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($pages as $page) {
    if ($page['built']) {
        continue;
    }
    $route = Route::get($page['path'], ComingSoonController::class)
        ->defaults('page', $page['id'])
        ->name('pages.'.$page['id']);
    if ($page['adminOnly'] ?? false) {
        $route->middleware(['auth', 'admin']);
    }
}

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
