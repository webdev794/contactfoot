<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\BellEmails;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The bell emails' unsubscribe link (decisions.md 2026-12-30 "Bell emails"): signed (relative signature, works in the
 * /ContactFoot subfolder), never expires, no sign-in. Opening it shows one page with "Stop these emails" and "Stop all
 * Contactfoot emails" (a link opened by a mail scanner changes nothing); mail apps' own unsubscribe button posts
 * "List-Unsubscribe=One-Click" to the same address (RFC 8058, no CSRF token: the signature is the proof). The page shows
 * nothing about the account. An altered link gets "This link does not work".
 */
class EmailUnsubscribeController extends Controller
{
    public function show(Request $request, int $user, string $kind): Response
    {
        $valid = self::validLink($request) && User::whereKey($user)->exists();

        return Inertia::render('emails/unsubscribe', [
            'state' => $valid ? 'ask' : 'invalid',
            'kind' => $kind,
            'done' => $valid ? session('unsubscribed') : null,
            'action' => $valid ? $request->fullUrl() : null,
        ]);
    }

    public function store(Request $request, int $user, string $kind): RedirectResponse|HttpResponse
    {
        $account = self::validLink($request) ? User::find($user) : null;
        if ($account === null) {
            abort(403);
        }
        $all = $request->input('choice') === 'all';
        $account->forceFill($all ? ['email_updates' => false, 'email_messages' => false] : [$kind === BellEmails::MESSAGES ? 'email_messages' : 'email_updates' => false]);
        if ($account->isDirty()) {
            $account->save();
        }
        AuditLog::record(null, 'bell_email.unsubscribed', $account, ['kind' => $all ? 'all' : $kind]);
        // A mail app's one-click button only needs a 2xx answer.
        if ($request->input('List-Unsubscribe') === 'One-Click') {
            return response()->noContent();
        }

        return redirect()->to($request->fullUrl())->with('unsubscribed', $all ? 'all' : $kind);
    }

    /** Signed link (relative signature); the phone app adds ?lang= to the links it opens (B299), nothing else may change. */
    private static function validLink(Request $request): bool
    {
        return $request->hasValidSignatureWhileIgnoring(['lang'], false);
    }
}
