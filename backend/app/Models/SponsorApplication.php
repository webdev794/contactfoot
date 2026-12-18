<?php

namespace App\Models;

use App\Notifications\SponsorApplicationReceived;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Network › Sponsors: a player's application to a sponsor's programme (kit, mobile data, plans…). No message, no money:
 * it only tells the sponsor "I am interested"; the sponsor may then write to the applicant in Messages, where the
 * usual safety rules apply (Conversation::directBlockReason).
 *
 * Safety (task rule, 2026-12-18): sponsors never contact under-18s or players without a date of birth. So only adult
 * players with a date of birth apply for themselves; a child under 18 never applies: a parent or guardian with a
 * consented link (User::isConsentedGuardian, the B50/Q19 link) applies for them from their own account (for_child).
 * The sponsor then sees only the parent's name, never the child's, and can write only to the parent.
 * Apply only through submit(), after blockReason().
 */
class SponsorApplication extends Model
{
    protected $fillable = ['sponsor_profile_id', 'user_id', 'for_child'];

    protected function casts(): array
    {
        return ['for_child' => 'boolean'];
    }

    public function sponsorProfile(): BelongsTo
    {
        return $this->belongsTo(SponsorProfile::class);
    }

    /** The applicant: an adult player, or the parent or guardian applying for a child (for_child). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Why $user may not apply (for themselves, or for their child when $forChild), null when allowed.
     * Codes (sponsors.errors.*): suspended, wrong_role, minor, date_of_birth_required, not_guardian.
     */
    public static function blockReason(User $user, bool $forChild): ?string
    {
        if ($user->isSuspended()) {
            return 'suspended';
        }
        if ($user->isSponsor()) {
            return 'wrong_role';
        }
        // B82: an account with a date of birth under 18 never applies, also not "for a child" (the sponsor would see
        // a minor's name). Q20: a guardian link counts for adults only.
        if ($user->isMinor()) {
            return 'minor';
        }
        if ($forChild) {
            return $user->isConsentedGuardian() ? null : 'not_guardian';
        }
        if (! $user->isPlayer()) {
            return 'wrong_role';
        }

        return $user->dateOfBirth() === null ? 'date_of_birth_required' : null;
    }

    /** Stores the application and rings the sponsor's bell. Check blockReason() and an earlier application first. */
    public static function submit(SponsorProfile $profile, User $user, bool $forChild): self
    {
        $application = self::create([
            'sponsor_profile_id' => $profile->id,
            'user_id' => $user->id,
            'for_child' => $forChild,
        ]);
        $profile->user?->notify(new SponsorApplicationReceived($application));

        return $application;
    }

    /** Shown to the sponsor: a child's application only while the parent's consented link still exists. */
    public function isShownToSponsor(): bool
    {
        $user = $this->user;
        if ($user === null || $user->isSuspended()) {
            return false;
        }

        return self::blockReason($user, $this->for_child) === null;
    }
}
