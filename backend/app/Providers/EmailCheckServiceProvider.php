<?php

namespace App\Providers;

use App\Models\EmailCheck;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Email check (Q21, App\Models\EmailCheck): its rate limits and the hook on email changes (the change itself is saved by
 * Settings › Profile; any saved change of users.email starts a check while email is set up).
 */
class EmailCheckServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $limits = [
            // "Send a new link" on the "Confirm your email address" page (each one sends an email).
            'email-check-send' => [2, 10],
            // Opening an emailed link (guests by IP: the link works without signing in).
            'email-check-link' => [10, 60],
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

        User::updated(function (User $user) {
            if ($user->wasChanged('email')) {
                EmailCheck::start($user);
            }
        });
    }
}
