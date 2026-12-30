<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\EmailCheck;
use App\Services\BellEmails;
use App\Services\MailSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings › Emails (decisions.md 2026-12-30 "Bell emails"): which bells are also emailed to the account (App\Services\
 * BellEmails): important updates and new messages, both on by default; both off = no emails. The page says when email is
 * not set up yet, when the address is still to confirm and, for an under-18, that club news goes to the parent or guardian.
 */
class EmailChoicesController extends Controller
{
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('settings/emails', [
            'choices' => ['updates' => (bool) $user->email_updates, 'messages' => (bool) $user->email_messages],
            'email' => $user->email,
            'setUp' => MailSettings::isSetUp(),
            'unconfirmed' => EmailCheck::required($user),
            'minor' => $user->isMinor(),
            'hours' => BellEmails::MESSAGE_HOURS,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'updates' => ['required', 'boolean'],
            'messages' => ['required', 'boolean'],
        ]);
        $user = $request->user();
        $user->forceFill(['email_updates' => (bool) $data['updates'], 'email_messages' => (bool) $data['messages']]);
        if ($user->isDirty()) {
            $user->save();
            AuditLog::record($user, 'bell_email.choices', $user, ['updates' => $user->email_updates, 'messages' => $user->email_messages]);
        }

        return back();
    }
}
