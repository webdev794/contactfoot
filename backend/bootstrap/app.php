<?php

use App\Http\Middleware\AdminTwoFactorGate;
use App\Http\Middleware\EmailCheckNotice;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // JSON API for the phone app (mobile/): prefix /api, stateless "api" middleware group.
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // No-SSH maintenance page, without the "web" middleware group (see routes/deploy.php).
        then: fn () => Route::group([], __DIR__.'/../routes/deploy.php'),
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            SetLocale::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            // Email check (Q21): after a sign-up or an email change that needs confirming, show where the link went.
            EmailCheckNotice::class,
            // Admin two-factor sign-in (decisions.md 2026-12-30): the code for a session opened without it; with the switch on,
            // an admin account without it reaches only the set-up page.
            AdminTwoFactorGate::class,
        ]);

        $middleware->alias(['admin' => EnsureUserIsAdmin::class]);

        // Bell emails: mail apps' one-click unsubscribe (RFC 8058) posts without a CSRF token; the link's signature is the proof.
        $middleware->validateCsrfTokens(except: ['emails/unsubscribe/*']);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Laravel's error pages are translated (lang/*.json): a request refused before SetLocale ran (an unknown
        // address, an expired form) gets them in the visitor's language too. Returns null: the normal rendering follows.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            SetLocale::forErrorPage($request);
            // A JSON 419 (expired session / missing XSRF token) carries Laravel's English "CSRF token mismatch.":
            // answer with the 419 page's translated title instead.
            if ($e->getStatusCode() === 419 && $request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => __('Page Expired')], 419, $e->getHeaders());
            }

            return null;
        });

        // B38/B39: a request refused before the controller (rate limit, body over PHP's post_max_size).
        // Inside the site (Inertia visit) answer with a short body that only carries the translation key:
        // the page's RequestNotice shows the translated message and keeps the page as it was, instead of
        // the raw error page in a modal. Plain browser requests get the error views (errors/413; errors/429 in the
        // visitor's language, B130: e.g. reloading "Compare players", the one throttled page that is a full page).
        $exceptions->render(function (ThrottleRequestsException|PostTooLargeException $e, Request $request) {
            if (! $request->header('X-Inertia')) {
                return null;
            }
            $key = $e instanceof PostTooLargeException ? 'errors.too_big' : 'errors.too_many_requests';

            return response($key, $e->getStatusCode(), [...$e->getHeaders(), 'Content-Type' => 'text/plain; charset=UTF-8']);
        });
    })->create();
