<?php

use App\Http\SubfolderRequest;

define('LARAVEL_START', microtime(true));

// Subfolder install on shared hosting (e.g. public_html/ContactFoot): the .htaccess in the project root
// passes /ContactFoot/opportunities on to public/index.php, so the server reports the script as
// /ContactFoot/public/index.php. Laravel would then not find "/opportunities" in the address and answer
// 404. Report the script as /ContactFoot/index.php instead: Laravel then routes "/opportunities" and
// builds /ContactFoot/... URLs. No effect when the web root is public/ itself or under `php artisan serve`.
$script = $_SERVER['SCRIPT_NAME'] ?? '';
if (str_ends_with($script, '/public/index.php')) {
    $folder = substr($script, 0, -strlen('/public/index.php'));
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if ($path !== $folder.'/public' && ! str_starts_with($path, $folder.'/public/')) {
        $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $folder.'/index.php';
    }
}
unset($script, $folder, $path);

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request (SubfolderRequest: Home of a subfolder install also with cached routes, B120)...
(require_once __DIR__.'/../bootstrap/app.php')
    ->handleRequest(SubfolderRequest::capture());
