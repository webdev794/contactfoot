<?php

namespace App\Services;

use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Vite;
use Throwable;

/**
 * Address of a language's translation chunk in the production build (decisions.md 2026-12-30 "Offers board under
 * 3 s on 3G"): app.blade.php preloads the page language's chunk next to app.js, so the texts arrive in parallel
 * instead of after app.js has run. Null while Vite's dev server runs, for an unknown language, or when the build has
 * no such chunk (the page then loads it itself, as before).
 */
class LocaleCatalog
{
    public static function url(string $locale): ?string
    {
        if (! array_key_exists($locale, SetLocale::LOCALES) || Vite::isRunningHot()) {
            return null;
        }
        try {
            return Vite::asset("../packages/shared/src/i18n/locales/{$locale}.json");
        } catch (Throwable) {
            return null;
        }
    }
}
