<?php

namespace App\Http;

use Illuminate\Http\Request;

/**
 * The request class of the web front controller (public/index.php), for a site installed in a subfolder of shared
 * hosting (the test server: https://host/ContactFoot/, script /ContactFoot/index.php).
 *
 * B120: Symfony finds the base URL "/ContactFoot" only in addresses that go on after the folder with a slash
 * ("/ContactFoot/", "/ContactFoot/news"). With cached routes (route:cache, optimize), Laravel matches a copy of the
 * request without its trailing slash, so Home "/ContactFoot/" became "/ContactFoot": no base URL was found, the
 * router looked for a route "/ContactFoot" and answered 405 ("The GET method is not supported for route /. Supported
 * methods: HEAD"). Here the folder itself, written without the slash, is read as the base URL too, so its path is
 * "/" (Home), cached or not. Every other address keeps Symfony's reading; at the domain root (script /index.php) and
 * under `php artisan serve` nothing changes.
 */
class SubfolderRequest extends Request
{
    protected function prepareBaseUrl(): string
    {
        $baseUrl = parent::prepareBaseUrl();
        if ($baseUrl !== '') {
            return $baseUrl;
        }

        // The folder of the front controller (".../ContactFoot" for /ContactFoot/index.php), when it is the script.
        $script = (string) $this->server->get('SCRIPT_NAME', '');
        $file = basename((string) $this->server->get('SCRIPT_FILENAME', ''));
        if ($file === '' || basename($script) !== $file) {
            return '';
        }
        $folder = rtrim(str_replace('\\', '/', dirname($script)), '/');
        if ($folder === '' || $folder === '.') {
            return '';
        }
        $path = explode('?', $this->getRequestUri(), 2)[0];

        return rawurldecode($path) === $folder ? $path : '';
    }
}
