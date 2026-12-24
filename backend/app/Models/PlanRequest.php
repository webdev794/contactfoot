<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Plans: a member's request for the plan of their account type. There is no payment on Contactfoot for now, so "Choose"
 * only stores this request (one per account, the period chosen, the date it was asked); the Contactfoot team contacts
 * the member when plans open. Nothing is paid, no price is stored, the member's plan does not change.
 *
 * Who asks for what (planFor, same as packages/shared/src/plans.ts planForRole): players Player Pro, coaches Coach Pro,
 * clubs, academies, agents and scouts Club / Agent. Photographer Pro is asked for on the Photographers page
 * (photographer_profiles.pro_requested_at), sponsors ask for a sponsor pack on the Sponsors page, admins for nothing.
 * Safety (B50/Q19 rules, decisions.md 2026-12-22): an account under 18 by date of birth never asks for a plan itself (for
 * a player, a parent or guardian whose link counts asks for a Player Pro gift, PlanGift; a coach under 18 gets no plan
 * at all, B222); a player without a date of birth adds it first (it could be a child). Ask only through blockReason().
 */
class PlanRequest extends Model
{
    /** Plans that are asked for on the Plans page. */
    public const PLANS = ['player_pro', 'coach_pro', 'club_agent'];

    protected $fillable = ['user_id', 'plan', 'period', 'requested_at'];

    /** Administration › Requests (part 3b): the team's status of a request (null = waiting). */
    public const REVIEW_STATUSES = ['contacted', 'closed'];

    protected function casts(): array
    {
        return ['requested_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Administration › Requests: a new request (another plan: a new date) waits for the team again.
        static::saving(function (PlanRequest $r) {
            if ($r->exists && $r->isDirty('requested_at')) {
                $r->review_status = null;
                $r->reviewed_at = null;
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The plan this account type can ask for, or null (sponsors, admins). */
    public static function planFor(User $user): ?string
    {
        return match (true) {
            $user->isPlayer() => 'player_pro',
            $user->isCoach() => 'coach_pro',
            $user->isClub(), $user->isAgent(), $user->isScout() => 'club_agent',
            $user->isPhotographer() => 'photographer_pro',
            default => null,
        };
    }

    /**
     * The member's plan now: players and coaches have one on their passport ("free" for everyone until payments exist;
     * the demo player Yaya Kouamé shows Player Pro, as in the design). Null for the other account types.
     */
    public static function currentPlan(User $user): ?string
    {
        if ($user->isPlayer()) {
            return $user->playerProfile?->plan ?? 'free';
        }
        if ($user->isCoach()) {
            return $user->coachProfile?->plan ?? 'free';
        }

        return null;
    }

    /**
     * Why $user may not ask for $plan here, null when allowed. Codes (pricing.errors.*): suspended, wrong_role (not the
     * plan of this account type), photographer (Photographer Pro is asked for on the Photographers page), minor (a player
     * under 18: their parent or guardian can ask for a Player Pro gift), minor_coach (a coach under 18: no plan and no
     * gift, gifts are Player Pro for player accounts only, B222), date_of_birth_required (players), current_plan (already
     * the member's plan).
     */
    public static function blockReason(User $user, string $plan): ?string
    {
        if ($user->isSuspended()) {
            return 'suspended';
        }
        if (self::planFor($user) !== $plan) {
            return 'wrong_role';
        }
        if (! in_array($plan, self::PLANS, true)) {
            return 'photographer';
        }
        if ($user->isMinor()) {
            return $user->isPlayer() ? 'minor' : 'minor_coach';
        }
        // B50: a player without a date of birth may be a child (a consented guardian asks for themselves with one too,
        // as for Sponsors; for their child they use a gift).
        if ($user->isPlayer() && $user->dateOfBirth() === null) {
            return 'date_of_birth_required';
        }

        return self::currentPlan($user) === $plan ? 'current_plan' : null;
    }
}
