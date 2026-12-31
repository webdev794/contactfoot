<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/**
 * The privacy policy (/privacy) and the account deletion page (/account-deletion): public pages, no sign-in needed (Google
 * Play asks for both URLs), in the 8 languages, inside the phone app too (decisions.md 2026-12-28). Draft texts written
 * from what the site really stores, to be checked by the client's lawyer before launch (requirements.md section 5).
 * Nothing is stored or sent from these pages, so there is no limiter and nothing to export or erase.
 */
class LegalController extends Controller
{
    /** The day the texts were last changed ("Y-m-d"), shown on both pages. */
    public const UPDATED = '2026-12-31';

    public function privacy(): Response
    {
        return Inertia::render('legal/privacy', [
            'updated' => self::UPDATED,
            // "A sign-in session ends after N minutes without activity": the site's real setting.
            'sessionMinutes' => (int) config('session.lifetime'),
        ]);
    }

    public function accountDeletion(): Response
    {
        return Inertia::render('legal/account-deletion', ['updated' => self::UPDATED]);
    }
}
