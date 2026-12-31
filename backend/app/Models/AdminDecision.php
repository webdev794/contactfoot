<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Administration part 1 (decisions.md 2026-12-23): one decision of the Contactfoot team, with who and when and the reason
 * typed (shown to the member or club concerned, never to anyone else). The current state lives on the subject; this
 * is the history the page shows (latest decision of each item, with Undo) and what the member gets in "copy my data".
 * Rows go with the member's account (user_id) or the club (club_id); `decided_by` becomes null when the admin's account
 * is erased. Written only by App\Services\AdminChecks and App\Services\AdminAccounts, next to the model methods that
 * write audit_log (without the reason: audit rows stay anonymised).
 *
 * Part 2a (decisions.md 2026-12-24): decisions of the Reports tab (kind REPORT: about an offer, a trial day, a Community
 * post, a conversation, a guardian link or a single report = `subject`) and of the Guardian links tab (kind GUARDIAN_LINK,
 * subject the link) are written by App\Services\AdminReports and App\Services\AdminGuardians. club_id / user_id are set
 * only when the reason was shown to that club's staff or member in their bell; a note for the team only (closing reports,
 * guardian links) has neither, so it is never in a member's "copy my data".
 *
 * Part 2b (decisions.md 2026-12-24): decisions of the Sponsor texts tab (kind SPONSOR_TEXT, subject the version of the
 * texts, user the sponsor: the reason of a refusal is shown to them) are written by App\Services\AdminSponsorTexts.
 */
class AdminDecision extends Model
{
    public const UPDATED_AT = null;

    // What was decided about (kind).
    public const CLUB = 'club';

    public const AGENT_LICENCE = 'agent_licence';

    public const COACH_LICENCE = 'coach_licence';

    public const PHOTOGRAPHER_PROFILE = 'photographer_profile';

    public const SPONSOR_PROFILE = 'sponsor_profile';

    public const ACCOUNT = 'account';

    /** Part 2a: a case of the Reports tab (subject: the offer, trial day, post, conversation, guardian link or report). */
    public const REPORT = 'report';

    /** Part 2a: a guardian link on hold (subject: the link; ended links are deleted, the row stays). */
    public const GUARDIAN_LINK = 'guardian_link';

    /** Part 2b: a version of a sponsor's public texts (subject: the SponsorText; user_id: the sponsor, who gets the bell). */
    public const SPONSOR_TEXT = 'sponsor_text';

    // The decision.
    public const VERIFIED = 'verified';

    public const REFUSED = 'refused';

    public const CHECKED = 'checked';

    public const NOT_CONFIRMED = 'not_confirmed';

    /** A decision taken back: the club / licence / profile waits for a decision again. */
    public const UNDONE = 'undone';

    public const SUSPENDED = 'suspended';

    public const REACTIVATED = 'reactivated';

    // Part 2a, Reports tab (AdminReports::DECISIONS): the reports are taken in hand (in progress), closed (handled,
    // dismissed, no action), or the item itself is decided (offers and trial days put back or removed; Community posts
    // shown again or removed ("keep hidden"); a member of a conversation warned or suspended). UNDONE: a decision taken
    // back (the reports open again).
    public const IN_PROGRESS = 'in_progress';

    public const HANDLED = 'handled';

    public const DISMISSED = 'dismissed';

    public const NO_ACTION = 'no_action';

    public const PUT_BACK = 'put_back';

    public const REMOVED = 'removed';

    public const RESTORED = 'restored';

    public const WARNED = 'warned';

    // "Report this profile" (decisions.md 2026-12-31): a reported profile hidden from the directories (HiddenByTeam);
    // shown again: RESTORED.
    public const HIDDEN = 'hidden';

    // Part 2a, Guardian links tab: the hold is released (the link counts again) or the link is ended.
    public const RELEASED = 'released';

    public const ENDED = 'ended';

    // Part 2b, Sponsor texts tab: the version is approved (players see it) or refused (REFUSED, with the reason).
    public const APPROVED = 'approved';

    // Part 3b (decisions.md 2026-12-24). Requests tab (kind REQUEST; subject a PlanRequest, PlanGift or the
    // PhotographerProfile of a Photographer Pro request): marked contacted or closed, with a note for the team only (no
    // user_id). Contract status tab (kind CONTRACT; subject the player, user_id the player: the reason of a rejection is
    // in their bell): the team confirms or rejects a contract status for a club that is not on Contactfoot.
    public const REQUEST = 'request';

    public const CONTRACT = 'contract_status';

    public const CONTACTED = 'contacted';

    public const CLOSED = 'closed';

    public const CONFIRMED = 'confirmed';

    public const REJECTED = 'rejected';

    // Part 3c (decisions.md 2026-12-28), Career checks tab (kind CAREER_CHECK; subject the CareerEntry, user_id the player:
    // the reason is in their bell): the entry checked at a trial day (CHECKED) or back to "Declared" (DECLARED).
    public const CAREER_CHECK = 'career_check';

    public const DECLARED = 'declared';

    // Coaches (decisions.md 2026-12-30), Career checks tab, coaches' section (user_id the coach: the reason is in their bell):
    // a coaching career entry checked by the team (CHECKED) or back to "Declared" (DECLARED), subject the
    // CoachCareerEntry; a diploma verified (VERIFIED) or refused (REFUSED), subject the CoachDiploma.
    public const COACH_CAREER_CHECK = 'coach_career_check';

    public const COACH_DIPLOMA = 'coach_diploma';

    // B33 follow-up (decisions.md 2026-12-29), Accounts tab (kind DATE_OF_BIRTH; user_id the member: the reason is in
    // their bell): the date of birth of their passport corrected by the team; `details` = {from, to} (the two dates).
    public const DATE_OF_BIRTH = 'date_of_birth';

    public const CORRECTED = 'corrected';

    // "Found on the web" offers (decisions.md 2026-12-31), Web offers tab (kind WEB_OFFER; subject the Offer; no club_id or
    // user_id: the reason is for the team only, never in a member's "copy my data"): the team takes a web offer off the
    // board (UNPUBLISHED: it can publish it again) or removes it (REMOVED).
    public const WEB_OFFER = 'web_offer';

    public const UNPUBLISHED = 'unpublished';

    /** Longest reason accepted (characters, after cleaning). */
    public const MAX_REASON = 300;

    /** Shortest reason accepted where one is needed (a refusal, "not confirmed", a suspension or reactivation). */
    public const MIN_REASON = 3;

    protected $fillable = ['kind', 'decision', 'club_id', 'user_id', 'reason', 'decided_by', 'subject_type', 'subject_id', 'details'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'details' => 'array'];
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    /** The member concerned (profile owner, or the account suspended / reactivated). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** Part 2a: what a Reports or Guardian links decision was about (null once deleted, e.g. an ended link). */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public static function record(User $admin, string $kind, string $decision, ?Club $club, ?User $user, ?string $reason = null, ?Model $subject = null, ?array $details = null): self
    {
        return static::create([
            'kind' => $kind,
            'decision' => $decision,
            'club_id' => $club?->id,
            'user_id' => $user?->id,
            'reason' => $reason !== null && $reason !== '' ? $reason : null,
            'decided_by' => $admin->id,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'details' => $details,
        ]);
    }
}
