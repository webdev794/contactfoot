<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\EmailCheck;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EmailVerificationPromptController extends Controller
{
    /**
     * "Confirm your email address" (Q21, App\Models\EmailCheck): where the link went, "Send a new link", "Change the
     * address" and "Continue". An account with nothing to confirm (email not set up, made before, or confirmed) goes Home.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        $row = EmailCheck::required($user) ? EmailCheck::pendingFor($user) : null;
        if ($row === null) {
            return redirect()->route('home');
        }

        return Inertia::render('auth/verify-email', [
            'state' => 'pending',
            'email' => $user->email,
            'sent' => $row->sent_at !== null,
            'status' => $request->session()->get('status'),
            'continueUrl' => self::continueUrl($request),
        ]);
    }

    /** Where "Continue" goes: the page the sign-up or the change would have opened (this site only), else Home. */
    public static function continueUrl(Request $request): string
    {
        $url = $request->session()->get('email_check.continue');
        $root = rtrim(url('/'), '/');

        return is_string($url) && ($url === $root || str_starts_with($url, $root.'/')) ? $url : route('home');
    }
}
