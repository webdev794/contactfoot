<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Services\AdminTwoFactors;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin two-factor sign-in (decisions.md 2026-12-30), on every website request of an admin account (other accounts pass
 * at no cost: the role is checked first):
 * - an admin who set it up but whose session was opened without the code (a "remember me" cookie, a session from before
 *   the set-up on another device) is signed out of this session only and asked for the code, then comes back here;
 * - with the switch "Require two-factor sign-in for admin accounts" on, an admin without it reaches only the set-up page
 *   (and can sign out or change the language).
 */
class AdminTwoFactorGate
{
    /** Routes an admin who must set it up can still use. */
    private const SETUP_ROUTES = ['admin.two_factor', 'admin.two_factor.*', 'logout', 'locale.update'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user?->isAdmin() || $request->routeIs('logout')) {
            return $next($request);
        }

        if (AdminTwoFactors::confirmedFor($user) !== null) {
            if ($request->session()->get(AdminTwoFactors::SESSION_PASSED) === $user->id) {
                return $next($request);
            }
            // Signed out of this browser only: the account's other sessions and its "remember me" token stay as they are.
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->regenerate();
            TwoFactorChallengeController::begin($request, $user, false);

            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                abort(401);
            }
            // Back to this page after the code (a form sent from a page: back to that page).
            $request->session()->put('url.intended', $request->isMethod('GET') ? $request->fullUrl() : url()->previous());

            return redirect()->route('two_factor.challenge');
        }

        if (AdminTwoFactors::required() && ! $request->routeIs(...self::SETUP_ROUTES)) {
            return redirect()->route('admin.two_factor');
        }

        return $next($request);
    }
}
