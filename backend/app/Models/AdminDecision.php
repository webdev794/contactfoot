<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Administration part 1 (decisions.md 2026-12-23): one decision of the Contactfoot team, with who and when and the reason
 * typed (shown to the member or club concerned, never to anyone else). The current state lives on the subject; this
 * is the history the page shows (latest decision of each item, with Undo) and what the member gets in "copy my data".
 * Rows go with the member's account (user_id) or the club (club_id); `decided_by` becomes null when the admin's account
 * is erased. Written only by App\Services\AdminChecks and App\Services\AdminAccounts, next to the model methods that
 * write audit_log (without the reason: audit rows stay anonymised).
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

    // The decision.
    public const VERIFIED = 'verified';

    public const REFUSED = 'refused';

    public const CHECKED = 'checked';

    public const NOT_CONFIRMED = 'not_confirmed';

    /** A decision taken back: the club / licence / profile waits for a decision again. */
    public const UNDONE = 'undone';

    public const SUSPENDED = 'suspended';

    public const REACTIVATED = 'reactivated';

    /** Longest reason accepted (characters, after cleaning). */
    public const MAX_REASON = 300;

    /** Shortest reason accepted where one is needed (a refusal, "not confirmed", a suspension or reactivation). */
    public const MIN_REASON = 3;

    protected $fillable = ['kind', 'decision', 'club_id', 'user_id', 'reason', 'decided_by'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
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

    public static function record(User $admin, string $kind, string $decision, ?Club $club, ?User $user, ?string $reason = null): self
    {
        return static::create([
            'kind' => $kind,
            'decision' => $decision,
            'club_id' => $club?->id,
            'user_id' => $user?->id,
            'reason' => $reason !== null && $reason !== '' ? $reason : null,
            'decided_by' => $admin->id,
        ]);
    }
}
