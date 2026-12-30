<?php

namespace App\Http\Controllers;

use App\Models\EmailCheck;
use App\Models\Guardian;
use App\Models\GuardianInvitation;
use App\Models\Report;
use App\Models\User;
use App\Services\Codes;
use App\Services\MailSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Guardian link (Q20), shown on My passport › "Parent or guardian" (PassportController::guardianPanel). The child
 * (under 18 by date of birth) names a parent or guardian by email; the account with that email accepts (ticking "I am
 * the parent or legal guardian and 18 or over") or declines; either side ends the link; the child can report it
 * (on hold until an admin checks it). Rules in GuardianInvitation and Guardian. Errors: guardian.errors.*.
 * The answer to an invitation never depends on whether an account has that email.
 */
class GuardianController extends Controller
{
    public function invite(Request $request): RedirectResponse
    {
        $child = $request->user();
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']], ['email.*' => 'guardian.errors.email']);
        if ($reason = GuardianInvitation::inviteBlockReason($child, $data['email'])) {
            return back()->withErrors(['email' => 'guardian.errors.'.$reason]);
        }
        GuardianInvitation::invite($child, $data['email']);

        return back();
    }

    /**
     * "Send the email now" (decisions.md 2026-12-30): the child emails a waiting request made before email was set up
     * (or whose email failed). From then on it is an emailed request: only the account that opens the link can accept.
     */
    public function sendEmailNow(Request $request, GuardianInvitation $invitation): RedirectResponse
    {
        $child = $request->user();
        abort_unless($invitation->minor_user_id === $child->id, 404);
        if ($reason = $invitation->emailNowBlockReason($child)) {
            return back()->withErrors(['guardian' => 'guardian.errors.'.$reason]);
        }
        if (! $invitation->sendEmail($child)) {
            return back()->withErrors(['guardian' => 'guardian.errors.email_failed']);
        }

        return back();
    }

    /** The child takes back an invitation (waiting or declined). */
    public function cancel(Request $request, GuardianInvitation $invitation): RedirectResponse
    {
        abort_unless($invitation->minor_user_id === $request->user()->id, 404);
        $invitation->cancel($request->user());

        return back();
    }

    public function accept(Request $request, GuardianInvitation $invitation): RedirectResponse
    {
        $user = $request->user();
        $this->addressedTo($invitation, $user);
        if ($reason = $invitation->acceptBlockReason($user, $request->boolean('confirm'))) {
            return back()->withErrors(['guardian' => 'guardian.errors.'.$reason]);
        }
        $invitation->accept($user);

        return back();
    }

    /**
     * The link of an emailed request (part 3a, B99): signed (relative, so it works in a subfolder) and valid for
     * EMAIL_LINK_DAYS days; opened by the account holding the invited address, it lets that account accept on My passport.
     * Expired, altered, replaced by a newer request, or opened by another account: back to My passport with
     * guardian.errors.email_link_invalid (the same answer in every case).
     */
    public function emailLink(Request $request, int $invitation, string $token): RedirectResponse
    {
        $found = GuardianInvitation::find($invitation);
        // B299: the phone app adds ?lang= to the links it opens; nothing else may change.
        if (! $request->hasValidSignatureWhileIgnoring(['lang'], false) || $found === null || ! $found->confirmEmail($request->user(), $token)) {
            return to_route('passport', ['guardian' => 1])->withErrors(['guardian' => 'guardian.errors.email_link_invalid']);
        }

        // The account holds the invited address and opened the link sent to it: its own email check is done too (Q21).
        EmailCheck::confirmedByGuardianLink($request->user());

        return to_route('passport', ['guardian' => 1]);
    }

    public function decline(Request $request, GuardianInvitation $invitation): RedirectResponse
    {
        $user = $request->user();
        $this->addressedTo($invitation, $user);
        $invitation->decline($user);

        return back();
    }

    /** Either side ends the link. */
    public function end(Request $request, Guardian $link): RedirectResponse
    {
        $user = $request->user();
        abort_unless(in_array($user->id, [$link->guardian_user_id, $link->minor_user_id], true), 404);
        $link->end($user);

        return back();
    }

    /** The child reports their guardian: the link is on hold until an admin checks it (Report::created). */
    public function report(Request $request, Guardian $link): RedirectResponse
    {
        $user = $request->user();
        abort_unless($link->minor_user_id === $user->id, 404);
        $data = $request->validate([
            'type' => ['required', Codes::rule('report_types')],
            'description' => ['nullable', 'string', 'max:1000'],
        ], ['type.*' => 'guardian.errors.report_type', 'description.*' => 'guardian.errors.report_details']);

        Report::openOnce([
            'reporter_id' => $user->id,
            'reportable_type' => $link->getMorphClass(),
            'reportable_id' => $link->id,
            'type' => $data['type'],
        ], ['description' => $data['description'] ?? null]);

        return back();
    }

    /**
     * Only the account with the invitation's email answers it, while it waits and if it is shown to them (never to an
     * account under 18, B97); anyone else: 404 (ids not revealed).
     */
    private function addressedTo(GuardianInvitation $invitation, User $user): void
    {
        abort_unless($invitation->isShownTo($user), 404);
    }

    /**
     * My passport's "Parent or guardian" panel for $user (player and coach accounts), null when there is nothing to
     * show (an adult with no link and no invitation).
     *
     * @return array<string, mixed>|null
     */
    public static function panel(User $user): ?array
    {
        $links = Guardian::where('minor_user_id', $user->id)->orWhere('guardian_user_id', $user->id)
            ->with(['minor.playerProfile', 'minor.coachProfile', 'guardian.playerProfile', 'guardian.coachProfile'])
            ->orderBy('id')->get()
            ->map(fn (Guardian $l) => [
                'id' => $l->id,
                'side' => $l->minor_user_id === $user->id ? 'child' : 'guardian', // the viewer's side
                'name' => $l->minor_user_id === $user->id ? $l->guardian?->name : $l->minor?->name,
                'since' => $l->consent_at?->toDateString(),
                'state' => $l->stateReason(),
            ])->values();
        $sent = $user->guardianInvitationsSent()->orderBy('id')->get()
            ->map(fn (GuardianInvitation $i) => [
                'id' => $i->id, 'email' => $i->email, 'declined' => $i->declined_at !== null, 'sent_at' => $i->updated_at?->toDateString(),
                // The email to the invited address (decisions.md 2026-12-30): sent on that day; null and "can_email" when
                // it was never sent (made before email was set up) or failed.
                'emailed_at' => $i->email_sent_at?->toDateString(),
                'email_failed' => $i->needsEmailLink() && $i->email_sent_at === null,
                'can_email' => $i->emailNowBlockReason($user) === null,
            ])->values();
        // Never to an account under 18 (B97); the child's name only if it passes the contact checker, else null.
        $received = GuardianInvitation::shownTo($user)->with('minor.playerProfile', 'minor.coachProfile')->orderBy('id')->get()
            ->filter(fn (GuardianInvitation $i) => $i->minor !== null)
            ->map(fn (GuardianInvitation $i) => [
                'id' => $i->id,
                'child' => GuardianInvitation::shownName($i->minor),
                'sent_at' => $i->updated_at?->toDateString(),
                // What stops accepting, the box aside (e.g. guardian_minor, child_unavailable).
                'block' => $i->acceptBlockReason($user, true),
            ])->values();
        $isChild = $user->isMinor();
        if (! $isChild && $links->isEmpty() && $sent->isEmpty() && $received->isEmpty()) {
            return null;
        }

        return [
            'isChild' => $isChild,
            // Email is set up: the child's request is emailed (the form's texts say so).
            'emailOn' => MailSettings::isSetUp(),
            // Why this account can't ask anyone (only when a child would see the form), null when it can.
            'inviteBlock' => $isChild ? GuardianInvitation::inviteBlockReason($user, '') : null,
            'links' => $links,
            'sent' => $sent,
            'received' => $received,
            'reportTypes' => Codes::list('report_types'),
        ];
    }
}
