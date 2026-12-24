<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * Website app mode (decisions.md 2026-12-24): the phone app shows the website's pages in a WebView whose User-Agent
 * carries "ContactfootApp/<version>". Such a request is in app mode, and the session remembers it, so a redirect or a
 * request made without the marker (a download handed to the phone) stays in app mode until the session ends (sign out).
 * In app mode the website hides its own header and footer (the app has its own tabs, menu, language picker and bell).
 */
class AppMode
{
    /** The app's marker in the User-Agent, e.g. "… ContactfootApp/1". */
    public const MARKER = '#\bContactfootApp/\d+#';

    public const SESSION_KEY = 'app_mode';

    /** Request attribute set once per request by resolve(). */
    private const ATTRIBUTE = 'contactfoot.app_mode';

    public static function fromUserAgent(?string $userAgent): bool
    {
        return is_string($userAgent) && preg_match(self::MARKER, $userAgent) === 1;
    }

    /** Decides app mode for this request (User-Agent marker, else the session) and remembers it in the session. */
    public static function resolve(Request $request): bool
    {
        $session = $request->hasSession() ? $request->session() : null;
        $on = self::fromUserAgent($request->userAgent());
        if ($on) {
            if ($session && $session->get(self::SESSION_KEY) !== true) {
                $session->put(self::SESSION_KEY, true);
            }
        } else {
            $on = $session?->get(self::SESSION_KEY) === true;
        }
        $request->attributes->set(self::ATTRIBUTE, $on);

        return $on;
    }

    public static function on(Request $request): bool
    {
        $value = $request->attributes->get(self::ATTRIBUTE);

        return is_bool($value) ? $value : self::resolve($request);
    }
}
