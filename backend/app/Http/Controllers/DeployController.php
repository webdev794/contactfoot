<?php

namespace App\Http\Controllers;

use App\Services\DemoDates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Maintenance page for shared hosting without SSH: after uploading a release, open {APP_URL}/_deploy,
 * paste DEPLOY_TOKEN and press the button. It runs what the README tells SSH users to type:
 * migrate --force, storage:link (if missing), optionally db:seed + demo:refresh-dates (demo data and its deadlines,
 * never in production: DemoDates::allowed()), then optimize:clear.
 *
 * - Off (404) unless DEPLOY_TOKEN in .env is at least 32 characters.
 * - Wrong token: 403, logged with the IP. The token is never shown, logged or echoed back.
 * - Rate-limited ("deploy" limiter, AppServiceProvider). Registered outside the "web" middleware group
 *   (bootstrap/app.php): no session, cookies or database needed, so it also works before the first migration.
 */
class DeployController extends Controller
{
    public const MIN_TOKEN_LENGTH = 32;

    public function show(): Response
    {
        abort_unless(self::enabled(), 404);

        return response()->view('deploy.form', [
            'action' => url('_deploy/run'),
            'canSeed' => DemoDates::allowed(),
            'steps' => null,
            'ok' => null,
        ])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }

    public function run(Request $request): Response
    {
        abort_unless(self::enabled(), 404);

        $token = $request->header('X-Deploy-Token') ?: $request->input('token', '');
        $token = is_string($token) ? $token : ''; // token[]=... would otherwise be a 500 (array to string)
        if (! hash_equals((string) config('app.deploy_token'), $token)) {
            Log::warning('Deploy page: wrong token', ['ip' => $request->ip()]);
            abort(403);
        }

        $seed = $request->boolean('seed') && DemoDates::allowed();
        $steps = [];
        $ok = true;

        $ok = $ok && $this->step($steps, 'migrate --force', fn () => Artisan::call('migrate', ['--force' => true]));
        if ($ok && $seed) {
            $ok = $this->step($steps, 'db:seed --force', fn () => Artisan::call('db:seed', ['--force' => true]));
            // Demo deadlines move forward again, so the demo offers and trials stay open on the test site (B57).
            $ok = $ok && $this->step($steps, 'demo:refresh-dates', fn () => Artisan::call('demo:refresh-dates'));
        }
        if ($ok) {
            $this->step($steps, 'storage:link', function () {
                if (file_exists(public_path('storage'))) {
                    return 'public/storage already exists.';
                }

                return Artisan::call('storage:link');
            });
        }
        // Always clear caches, even after a failed step, so the next try starts clean.
        $ok = $this->step($steps, 'optimize:clear', fn () => Artisan::call('optimize:clear')) && $ok;

        // Warning level on purpose: the test server logs only warnings and up (LOG_LEVEL=warning, B20), and the
        // live .env is never shipped, so a lower level would never reach the log there.
        Log::warning('Deploy page run', [
            'ip' => $request->ip(),
            'ok' => $ok,
            'steps' => array_map(fn ($s) => $s['command'].': '.($s['ok'] ? 'ok' : 'failed'), $steps),
        ]);

        if ($request->expectsJson()) {
            return response()->json(['ok' => $ok, 'steps' => $steps], $ok ? 200 : 500);
        }

        return response()->view('deploy.form', [
            'action' => url('_deploy/run'),
            'canSeed' => DemoDates::allowed(),
            'steps' => $steps,
            'ok' => $ok,
        ], $ok ? 200 : 500)->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }

    public static function enabled(): bool
    {
        return strlen((string) config('app.deploy_token')) >= self::MIN_TOKEN_LENGTH;
    }

    /**
     * Runs one step and records its console output (or error message).
     *
     * @param  array<int, array{command: string, ok: bool, output: string}>  $steps
     */
    private function step(array &$steps, string $command, callable $run): bool
    {
        try {
            $result = $run();
            $ok = ! is_int($result) || $result === 0;
            $output = is_string($result) ? $result : Artisan::output();
        } catch (Throwable $e) {
            $ok = false;
            $output = get_class($e).': '.$e->getMessage();
        }

        // Never echo the token back, whatever a command printed.
        $token = (string) config('app.deploy_token');
        $output = trim(str_replace($token, '[hidden]', $output));

        $steps[] = ['command' => $command, 'ok' => $ok, 'output' => $output];

        return $ok;
    }
}
