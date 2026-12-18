<?php

namespace App\Models;

use App\Notifications\SponsorApplicationReceived;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Network › Sponsors: a player's application to a sponsor's programme (kit, mobile data, plans…). No message, no money:
 * it only tells the sponsor "I am interested"; the sponsor may then write to the applicant in Messages, where the
 * usual safety rules apply (Conversation::directBlockReason).
 *
 * Safety (task rule, 2026-12-18): sponsors never contact under-18s or players without a date of birth. So only adult
 * players with a date of birth apply for themselves; a child under 18 never applies: a parent or guardian with a
 * consented link (User::isConsentedGuardian, the B50/Q19 link) applies for them from their own account (for_child).
 * The sponsor then sees only the parent's name, never the child's, and can write only to the parent.
 * B83: one application per person applied for and sponsor (for_user_id: the applicant themselves, or the child), so a
 * parent who is also an adult player applies for themselves and for each consented child. for_user_id is never shown
 * to the sponsor (hidden, also in the sponsor's data export).
 * Apply only through submit(), after blockReasonFor().
 */
class SponsorApplication extends Model
{
    protected $fillable = ['sponsor_profile_id', 'user_id', 'for_user_id', 'for_child'];

    /** The child's account id: the parent knows it, the sponsor must not get it (data export of received applications). */
    protected $hidden = ['for_user_id'];

    protected static function booted(): void
    {
        // Rows written without for_user_id (older callers): for themselves, or the parent's first consented child.
        static::creating(function (self $application) {
            if ($application->for_user_id === null && $application->user_id !== null) {
                $application->for_user_id = $application->for_child
                    ? (User::find($application->user_id)?->wards()->wherePivotNotNull('consent_at')->min('users.id') ?? $application->user_id)
                    : $application->user_id;
            }
        });
    }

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

    /** Who the application is for: the applicant themselves, or their child (for_child). Never shown to the sponsor. */
    public function forUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'for_user_id');
    }

    /**
     * The children $user may apply for (B83): linked with consent given, active, and not 18 yet (a child who turned 18
     * applies for themselves). Empty when $user may not apply for a child at all.
     *
     * @return Collection<int, User>
     */
    public static function childrenOf(User $user): Collection
    {
        if (self::blockReason($user, true) !== null) {
            return collect();
        }

        return $user->wards()->wherePivotNotNull('consent_at')->orderBy('users.id')->get()
            ->filter(fn (User $child) => self::isChildFor($user, $child))
            ->values();
    }

    /** $child counts as $parent's child here: consented link, active account, under 18 (or no date of birth yet). */
    private static function isChildFor(User $parent, User $child): bool
    {
        return $parent->isGuardianOf($child) && ! $child->isSuspended() && ($child->dateOfBirth() === null || $child->isMinor());
    }

    /**
     * Why $user may not apply for $child (null: for themselves), null when allowed. Codes as blockReason(), plus
     * not_guardian when $child is not one of childrenOf($user).
     */
    public static function blockReasonFor(User $user, ?User $child): ?string
    {
        if ($reason = self::blockReason($user, $child !== null)) {
            return $reason;
        }

        return $child !== null && ! self::isChildFor($user, $child) ? 'not_guardian' : null;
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

    /**
     * Stores the application and rings the sponsor's bell. Check blockReasonFor() and an earlier application for the
     * same person first. $forChild without $child: the parent's first child (childrenOf).
     */
    public static function submit(SponsorProfile $profile, User $user, bool $forChild, ?User $child = null): self
    {
        $child = $forChild ? ($child ?? self::childrenOf($user)->first()) : null;
        $application = self::create([
            'sponsor_profile_id' => $profile->id,
            'user_id' => $user->id,
            'for_user_id' => $child?->id ?? $user->id,
            'for_child' => $forChild,
        ]);
        $profile->user?->notify(new SponsorApplicationReceived($application));

        return $application;
    }

    /**
     * B86: an application a parent made for a child ends when the child turns 18 (read from the date of birth at read
     * time, nothing is updated): the sponsor no longer sees it (isShownToSponsor), the parent sees it as ended, and the
     * now-adult player may apply himself; his own application then replaces the ended one (one per person and sponsor).
     */
    public function hasEnded(): bool
    {
        $child = $this->forUser;

        return $this->for_child && $child !== null && $child->id !== $this->user_id
            && $child->dateOfBirth() !== null && ! $child->isMinor();
    }

    /**
     * Shown to the sponsor: a child's application only while the parent's consented link to that child still exists
     * and the child is under 18 (B86: hasEnded).
     */
    public function isShownToSponsor(): bool
    {
        $user = $this->user;
        if ($user === null || $user->isSuspended()) {
            return false;
        }
        if (! $this->for_child) {
            return self::blockReason($user, false) === null;
        }
        $child = $this->forUser;

        return $child !== null && $child->id !== $user->id && self::blockReasonFor($user, $child) === null;
    }
}
