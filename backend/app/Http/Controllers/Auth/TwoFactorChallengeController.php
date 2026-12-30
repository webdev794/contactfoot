<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Models\User;
use App\Services\AdminTwoFactors;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The second step of an admin's sign-in (decisions.md 2026-12-30): after the password, a code from the authenticator app
 * or a recovery code (AdminTwoFactors::verifyAtSignIn). The session holds only the waiting account's id for
 * PENDING_MINUTES; the account is signed in once the code is right. Errors are translation keys.
 */
class TwoFactorChallengeController extends Controller
{
    /** Puts a password sign-in on hold for its code (also used by AdminTwoFactorGate for a session opened without one). */
    public static function begin(Request $request, User $user, bool $remember): void
    {
        $request->session()->put(AdminTwoFactors::SESSION_PENDING, ['id' => $user->id, 'remember' => $remember, 'at' => now()->getTimestamp()]);
    }

    /** The waiting account, or null (none, expired, or no longer an admin with two-factor sign-in). */
    private function pending(Request $request): ?User
    {
        $pending = $request->session()->get(AdminTwoFactors::SESSION_PENDING);
        if (! is_array($pending) || ! isset($pending['id'], $pending['at'])
            || (int) $pending['at'] < now()->subMinutes(AdminTwoFactors::PENDING_MINUTES)->getTimestamp()) {
            return null;
        }
        $user = User::find((int) $pending['id']);

        return $user && AdminTwoFactors::confirmedFor($user) !== null ? $user : null;
    }

    public function create(Request $request): Response|RedirectResponse
    {
        if (! $this->pending($request)) {
            $request->session()->forget(AdminTwoFactors::SESSION_PENDING);

            return redirect()->route('login')->with('status', 'two_factor.expired');
        }

        return Inertia::render('auth/two-factor-challenge');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:64']], ['code.*' => 'two_factor.errors.code']);
        $user = $this->pending($request);
        if (! $user) {
            $request->session()->forget(AdminTwoFactors::SESSION_PENDING);

            return redirect()->route('login')->with('status', 'two_factor.expired');
        }

        AdminTwoFactors::verifyAtSignIn($user, $data['code']);

        $remember = (bool) ($request->session()->get(AdminTwoFactors::SESSION_PENDING)['remember'] ?? false);
        $request->session()->forget(AdminTwoFactors::SESSION_PENDING);
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();
        $request->session()->put(AdminTwoFactors::SESSION_PASSED, $user->id);
        SetLocale::rememberBrowserLanguage($request, $user);

        return redirect()->intended(route('home', absolute: false));
    }
}
