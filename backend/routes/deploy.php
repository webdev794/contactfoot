<?php

use App\Http\Controllers\DeployController;
use Illuminate\Support\Facades\Route;

// Shared-hosting maintenance page (no SSH): {APP_URL}/_deploy. Loaded from bootstrap/app.php outside
// the "web" group (no session, cookies or CSRF: the DEPLOY_TOKEN is the protection). 404 when
// DEPLOY_TOKEN is empty. See DeployController.
Route::middleware('throttle:deploy')->group(function () {
    Route::get('_deploy', [DeployController::class, 'show'])->name('deploy.show');
    Route::post('_deploy/run', [DeployController::class, 'run'])->name('deploy.run');
});
