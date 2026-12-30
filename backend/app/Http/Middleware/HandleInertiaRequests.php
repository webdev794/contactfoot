<?php

namespace App\Http\Middleware;

use App\Models\Conversation;
use App\Services\AppMode;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $locale = app()->getLocale();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            // Site folder on the host ("" at the domain root, "/ContactFoot" in a subfolder) for appUrl() in the UI.
            'basePath' => rtrim((string) parse_url(url('/'), PHP_URL_PATH), '/'),
            'auth' => [
                'user' => $user,
                // The Administration menu link (a suspended admin account can't open the page).
                'isAdmin' => (bool) $user?->isActiveAdmin(),
            ],
            // Website app mode (AppMode): the page is shown inside the phone app, so the layouts hide the site's header and footer.
            'appMode' => AppMode::on($request),
            // Data saver (decisions.md 2026-12-30): the signed-in account's own choice (auto / on / off), null for guests
            // (automatic). The browser decides "auto" from the connection (packages/shared/src/dataSaver.ts).
            'dataSaver' => $user?->data_saver ?? null,
            'locale' => $locale,
            'dir' => SetLocale::dir($locale),
            'locales' => collect(SetLocale::LOCALES)
                ->map(fn (string $name, string $code) => ['code' => $code, 'name' => $name])
                ->values(),
            'notifications' => fn () => [
                'unread' => $user ? $user->unreadNotifications()->count() : 0,
                // Unread conversations (My space › Messages); the bell polls messages.unread for fresh numbers.
                'messages' => $user ? Conversation::unreadCountFor($user) : 0,
            ],
        ];
    }
}
