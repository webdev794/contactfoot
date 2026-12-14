<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Language picker: remembers the choice in a cookie (1 year) and, when signed in, on the user. */
class LocaleController extends Controller
{
    public function update(Request $request): RedirectResponse|Response
    {
        $data = $request->validate([
            'locale' => ['required', 'string', Rule::in(array_keys(SetLocale::LOCALES))],
        ]);

        if ($user = $request->user()) {
            $user->forceFill(['language' => $data['locale']])->save();
        }

        $cookie = cookie()->forever(SetLocale::COOKIE, $data['locale']);

        // The picker posts with fetch and then reloads the page; plain form posts go back.
        if ($request->expectsJson()) {
            return response()->noContent()->withCookie($cookie);
        }

        return back()->withCookie($cookie);
    }
}
