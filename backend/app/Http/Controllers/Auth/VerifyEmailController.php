<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\EmailCheck;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class VerifyEmailController extends Controller
{
    /**
     * The emailed link (Q21, App\Models\EmailCheck). Works signed in or not. Expired, altered, or for an address the
     * account no longer has: the same "This link does not work" answer (with "Send a new link" for the signed-in account
     * that still has to confirm).
     */
    public function __invoke(Request $request, int $id, string $hash): Response
    {
        // B299: the phone app adds ?lang= to the links it opens; nothing else may change.
        $state = $request->hasValidSignatureWhileIgnoring(['lang'], false) ? EmailCheck::openLink($id, $hash) : 'invalid';
        $user = $request->user();
        $pending = $user !== null && EmailCheck::required($user);
        if ($user === null && $state === 'invalid') {
            // "Sign in to get a new link": after signing in, the "Confirm your email address" page (Home when nothing is left).
            $request->session()->put('url.intended', route('verification.notice'));
        }

        return Inertia::render('auth/verify-email', [
            'state' => $state,
            'email' => $pending ? $user->email : null,
            'canResend' => $pending,
            'continueUrl' => $user !== null ? route('home') : route('login'),
        ]);
    }
}
