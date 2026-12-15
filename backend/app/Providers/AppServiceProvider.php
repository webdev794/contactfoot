<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Services\Video\VideoStorage::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        self::useAppUrlAsRoot((string) config('app.url'));

        // Shared-hosting maintenance endpoint (routes/deploy.php): few tries per IP, wrong tokens included.
        RateLimiter::for('deploy', fn (Request $request) => [
            Limit::perMinute(5)->by('deploy-m:'.$request->ip()),
            Limit::perHour(20)->by('deploy-h:'.$request->ip()),
        ]);
    }

    /**
     * When the site is installed in a subfolder (APP_URL=https://host/ContactFoot) or behind https, build
     * every URL (url(), route(), redirects, asset() without ASSET_URL, Ziggy, Inertia) from APP_URL, so they
     * never point at /ContactFoot/public or at http://. At the domain root over http (local development:
     * APP_URL=http://127.0.0.1:8000) nothing changes: URLs follow the request as before.
     */
    public static function useAppUrlAsRoot(string $appUrl): void
    {
        $parts = parse_url($appUrl);
        if ($parts === false || empty($parts['host'])) {
            return;
        }

        $hasPath = trim($parts['path'] ?? '', '/') !== '';
        $isHttps = strtolower($parts['scheme'] ?? '') === 'https';
        if (! $hasPath && ! $isHttps) {
            return;
        }

        URL::forceRootUrl(rtrim($appUrl, '/'));
        if ($isHttps) {
            URL::forceScheme('https');
        }
    }
}
