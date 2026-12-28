<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AppMode;
use Closure;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Picks the website language: the `locale` cookie (chosen in this browser), else the signed-in
 * user's `language` column, else the browser's Accept-Language, else French (B14). Same list as packages/shared/src/i18n/index.ts.
 */
class SetLocale
{
    public const COOKIE = 'locale';

    public const DEFAULT = 'fr';

    /** code => name shown in the picker (endonym) */
    public const LOCALES = [
        'fr' => 'Français',
        'en' => 'English',
        'es' => 'Español',
        'pt' => 'Português',
        'de' => 'Deutsch',
        'ru' => 'Русский',
        'zh' => '中文',
        'ar' => 'العربية',
    ];

    public const RTL = ['ar'];

    /** Request attribute: the language was chosen by this middleware (see forErrorPage). */
    public const DETECTED = 'contactfoot.locale';

    public static function isSupported(mixed $locale): bool
    {
        return is_string($locale) && array_key_exists($locale, self::LOCALES);
    }

    public static function dir(string $locale): string
    {
        return in_array($locale, self::RTL, true) ? 'rtl' : 'ltr';
    }

    public static function fromCookie(Request $request): ?string
    {
        $value = $request->cookie(self::COOKIE);

        return self::isSupported($value) ? $value : null;
    }

    /**
     * After sign-in or sign-up: keep the language the visitor was browsing in (cookie) on the account.
     */
    public static function rememberBrowserLanguage(Request $request, User $user): void
    {
        $fromCookie = self::fromCookie($request);
        if ($fromCookie && $user->language !== $fromCookie) {
            $user->forceFill(['language' => $fromCookie])->save();
        }
    }

    public static function detect(Request $request): string
    {
        // A language chosen in this browser wins; signing in saves it on the account (see
        // rememberBrowserLanguage). The account's language is used where none was chosen yet.
        $fromCookie = self::fromCookie($request);
        if ($fromCookie) {
            return $fromCookie;
        }

        $fromUser = $request->user()?->language;
        if (self::isSupported($fromUser)) {
            return $fromUser;
        }

        return self::fromHeader($request) ?? self::DEFAULT;
    }

    /** The browser's Accept-Language: getLanguages() is ordered by q-value, e.g. ['ar_EG', 'en_US', 'en']. */
    public static function fromHeader(Request $request): ?string
    {
        foreach ($request->getLanguages() as $language) {
            $code = strtolower(substr($language, 0, 2));
            if (self::isSupported($code)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Laravel's error pages (404 for an unknown address, 419 for an expired form, 503…) for a request refused before this
     * middleware ran: the server messages are translated (lang/*.json), so pick the visitor's language from the
     * `locale` cookie (still encrypted when no route matched) or the browser, never the account (the session may not be
     * started). A request this middleware already handled keeps its language.
     */
    public static function forErrorPage(Request $request): void
    {
        if ($request->attributes->has(self::DETECTED)) {
            return;
        }
        $raw = $request->cookies->get(self::COOKIE);
        $fromCookie = self::isSupported($raw) ? $raw : null;
        if ($fromCookie === null && is_string($raw) && $raw !== '') {
            try {
                $encrypter = app('encrypter');
                $value = CookieValuePrefix::validate(self::COOKIE, $encrypter->decrypt($raw, false), $encrypter->getAllKeys());
                $fromCookie = self::isSupported($value) ? $value : null;
            } catch (Throwable) {
                // Not a cookie this site wrote: ignore it.
            }
        }
        app()->setLocale($fromCookie ?? self::fromHeader($request) ?? self::DEFAULT);
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Website app mode (AppMode): decided here because this middleware runs on every web request after the session.
        $appMode = AppMode::resolve($request);

        // "?lang=<code>" on a page address (the phone app opens every page with its own language, decisions.md
        // 2026-12-24): switches the site language as the picker does, for this browser (cookie) and, in the app, on the
        // signed-in account. Read only on page loads (GET); another value is ignored.
        $fromQuery = $request->isMethod('GET') ? $request->query('lang') : null;
        if (self::isSupported($fromQuery)) {
            if (self::fromCookie($request) !== $fromQuery) {
                Cookie::queue(cookie()->forever(self::COOKIE, $fromQuery));
                // Later code in this request reads the same language.
                $request->cookies->set(self::COOKIE, $fromQuery);
            }
            $user = $request->user();
            if ($appMode && $user && $user->language !== $fromQuery) {
                $user->forceFill(['language' => $fromQuery])->save();
            }
        }

        app()->setLocale(self::detect($request));
        $request->attributes->set(self::DETECTED, true);

        return $next($request);
    }
}
