<?php

namespace App\Http\Middleware;

use App\Models\EmailCheck;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Email check (Q21): when a check started in this request (sign-up or an email change while email is set up) and the
 * request ends with a redirect, the member is sent to "Confirm your email address" instead, which says where the link went;
 * its "Continue" button goes where the redirect pointed.
 */
class EmailCheckNotice
{
    public function handle(Request $request, Closure $next): Response
    {
        EmailCheck::$started = false;
        $response = $next($request);
        $user = $request->user();
        if (EmailCheck::$started && $response instanceof RedirectResponse && $user !== null && EmailCheck::required($user)) {
            EmailCheck::$started = false;
            $request->session()->put('email_check.continue', $response->getTargetUrl());

            return redirect()->route('verification.notice');
        }

        return $response;
    }
}
