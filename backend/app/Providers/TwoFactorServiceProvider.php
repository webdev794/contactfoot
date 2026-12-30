<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Admin two-factor sign-in (App\Services\AdminTwoFactors, decisions.md 2026-12-30): its rate limits. Wrong codes have
 * their own per-account pause besides these (AdminTwoFactors::MAX_WRONG).
 */
class TwoFactorServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $limits = [
            // The code typed after the password (guests: by IP and by the waiting sign-in).
            'two-factor' => [10, 60],
            // Administration › Two-factor sign-in: starting the set-up, confirming it, new recovery codes, resets.
            'admin-two-factor' => [10, 60],
        ];
        foreach ($limits as $name => [$perMinute, $perHour]) {
            RateLimiter::for($name, function (Request $request) use ($name, $perMinute, $perHour) {
                $who = $request->user()?->getAuthIdentifier() ?? 'ip:'.$request->ip();

                return [
                    Limit::perMinute($perMinute)->by($name.'-m:'.$who),
                    Limit::perHour($perHour)->by($name.'-h:'.$who),
                ];
            });
        }
    }
}
