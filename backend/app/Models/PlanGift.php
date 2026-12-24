<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Plans › "Gift a plan": a request to give a Player Pro plan (3, 6 or 12 months) to a player. There is no payment on
 * Contactfoot for now, so this only stores the request for the giver; the Contactfoot team contacts the giver when gifts
 * open. No payment detail is asked or stored, and nothing is sent to anyone: no bell, no message, no email.
 *
 * Safety (decisions.md 2026-12-22; spec: minors protected, the guardian acts for them; B50/Q19/Q20): a gift must never
 * let an adult reach a minor. So:
 * - The giver is not under 18 by date of birth and not suspended; a player without a date of birth adds it first (it
 *   could be a child), unless they are a parent or guardian whose link counts (Q19: counts as an adult).
 * - For their own child under 18, a parent or guardian whose link counts (Guardian::scopeCounting) picks the child
 *   (for_user_id): only player accounts, only while the link counts.
 * - For anyone else, the giver types the player's name or number (recipient) and declares the player is 18 or over: a
 *   player under 18 gets a gift only from their own parent or guardian. The text is never matched to an account (no
 *   lookup that would tell whether someone has an account) and never shown to anyone but the giver.
 * Ask only through blockReason() / childrenOf() first.
 */
class PlanGift extends Model
{
    /** Lengths offered (packages/shared/src/plans.ts GIFT_MONTHS). */
    public const MONTHS = [3, 6, 12];

    /** The plan given: Player Pro only (the design's "Gift Player Pro"). */
    public const PLAN = 'player_pro';

    /** Longest name or number typed for another player. */
    public const MAX_RECIPIENT = 80;

    /** Most gift requests waiting per giver (a sponsor's pack gives ten plans). */
    public const MAX_WAITING = 10;

    protected $fillable = ['user_id', 'for_user_id', 'recipient', 'plan', 'months'];

    protected $attributes = ['plan' => self::PLAN];

    protected function casts(): array
    {
        return ['months' => 'integer', 'reviewed_at' => 'datetime'];
    }

    /** The giver. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The giver's child the gift is for (null: another player, named in `recipient`). */
    public function forUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'for_user_id');
    }

    /**
     * Why $user may not ask for a gift at all, null when allowed. Codes (pricing.errors.*): suspended, gift_minor,
     * date_of_birth_required.
     */
    public static function blockReason(User $user): ?string
    {
        if ($user->isSuspended()) {
            return 'suspended';
        }
        if ($user->isMinor()) {
            return 'gift_minor';
        }
        if ($user->isPlayer() && $user->dateOfBirth() === null && ! $user->isConsentedGuardian()) {
            return 'date_of_birth_required';
        }

        return null;
    }

    /**
     * The children $user may ask for a gift for: player accounts under 18 linked to $user by a parent or guardian link
     * that counts now (consent, not on hold, child under 18, both accounts active). Empty when $user may not give.
     *
     * @return Collection<int, User>
     */
    public static function childrenOf(User $user): Collection
    {
        if (self::blockReason($user) !== null) {
            return collect();
        }

        return $user->countingWards()->where('users.role', 'player')->orderBy('users.id')->get();
    }

    /** A gift for a child still goes through the guardian: the giver's link to the child counts now. */
    public function linkCounts(): bool
    {
        if ($this->for_user_id === null) {
            return true;
        }
        $child = $this->forUser;

        return $child !== null && $this->user !== null && $this->user->isGuardianOf($child);
    }

    /**
     * The name or number as typed for another player, cleaned: invisible and direction-control characters left out,
     * line breaks and every kind of space made one space, trimmed.
     */
    public static function cleanRecipient(string $text): string
    {
        $text = (string) preg_replace('/\p{Cf}+/u', '', $text);
        $text = (string) preg_replace('/[\p{Cc}\p{Z}\s]+/u', ' ', $text);

        return trim($text);
    }

    /** A recipient is a name or a number: at least one letter or digit, at most MAX_RECIPIENT characters. */
    public static function isRecipient(string $clean): bool
    {
        return $clean !== '' && mb_strlen($clean) <= self::MAX_RECIPIENT && preg_match('/[\p{L}\p{N}]/u', $clean) === 1;
    }

    /** Two typed recipients name the same player (case and spaces aside). */
    public static function sameRecipient(?string $a, ?string $b): bool
    {
        return $a !== null && $b !== null && mb_strtolower(self::cleanRecipient($a)) === mb_strtolower(self::cleanRecipient($b));
    }
}
