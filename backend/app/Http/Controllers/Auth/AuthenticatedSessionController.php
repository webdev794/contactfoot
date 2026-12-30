<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\AdminTwoFactors;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Show the login page.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('auth/login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $user = $request->validatedUser();

        // Admin two-factor sign-in (decisions.md 2026-12-30): an admin account that set it up opens no session before its
        // code (or a recovery code) is given on the next step.
        if ($user instanceof User && AdminTwoFactors::confirmedFor($user) !== null) {
            $request->session()->regenerate();
            if ($request->boolean('stay')) {
                $request->session()->put('url.intended', url()->previous());
            }
            TwoFactorChallengeController::begin($request, $user, $request->boolean('remember'));

            return redirect()->route('two_factor.challenge');
        }

        Auth::login($user, $request->boolean('remember'));

        $request->session()->regenerate();

        // Keep the language chosen in this browser and save it on the account (B14).
        SetLocale::rememberBrowserLanguage($request, $request->user());

        // The header sign-in dialog asks to stay on the current page.
        if ($request->boolean('stay')) {
            return back();
        }

        return redirect()->intended(route('home', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
