<?php

namespace App\Providers;

use App\Services\BellEmails;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Bell emails (decisions.md 2026-12-30): every bell saved goes past BellEmails, which emails the important ones after the response. */
class BellEmailServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(BellEmails::class);
    }

    public function boot(): void
    {
        Event::listen(NotificationSent::class, fn (NotificationSent $e) => app(BellEmails::class)->noticed($e));
    }
}
