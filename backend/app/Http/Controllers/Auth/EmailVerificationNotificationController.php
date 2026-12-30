<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\EmailCheck;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EmailVerificationNotificationController extends Controller
{
    /**
     * "Send a new link" (Q21, App\Models\EmailCheck; limiter email-check-send). Nothing to confirm: Home.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! EmailCheck::required($user)) {
            return redirect()->route('home');
        }

        return redirect()->route('verification.notice')
            ->with('status', EmailCheck::send($user) ? 'link_sent' : 'link_failed');
    }
}
