<?php

namespace App\Models;

use App\Services\ContractBells;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * Data › "Free agents": the player's current club confirms (or rejects) the contract status the player declared on My
 * estimated value (decisions.md 2026-12-23). One row per player: the club's last decision on the declaration it saw.
 * The row keeps a copy of that declaration (months, day declared), so it counts only while the player's declaration is
 * still the same one (matches()); saving new months removes it (ValueSetting, "changing the declaration resets the
 * confirmation"). Written only through decide(), which records who decided and when, also in audit_log.
 * Rules on who may decide and what clubs see: App\Services\ContractStatus.
 *
 * Administration part 3b (decisions.md 2026-12-24): when the player's club is not a verified Contactfoot club (or two
 * verified clubs share its name), the Contactfoot team decides instead (decideByTeam): no club_id, by_team, the club name
 * as typed in My career then (it counts only while the latest season still names that club) and the admin_decisions row.
 */
class ContractConfirmation extends Model
{
    public const CONFIRMED = 'confirmed';

    public const REJECTED = 'rejected';

    public const CONFIRMED_ACTION = 'contract.confirmed';

    public const REJECTED_ACTION = 'contract.rejected';

    /** Nothing is mass assignable: see decide(). */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'contract_months' => 'integer',
            'declared_on' => 'date',
            'contract_ends_on' => 'date',
            'decided_at' => 'datetime',
            'by_team' => 'boolean',
        ];
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(User::class, 'player_user_id');
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::CONFIRMED;
    }

    public function isFreeAgent(): bool
    {
        return $this->contract_months === 0;
    }

    /** This decision is about the player's current declaration (same months, declared the same day). */
    public function matches(?ValueSetting $settings): bool
    {
        return $settings !== null && $settings->contract_months !== null && $settings->contract_set_on !== null
            && $this->contract_months === $settings->contract_months
            && $this->declared_on?->isSameDay($settings->contract_set_on);
    }

    /**
     * Months left until the confirmed end, counted from the fixed dates (as ValueSetting::monthsLeft counts the player's
     * own figure, so both pages show the same number): 0 from the stored end day (B145), null for a free agent.
     */
    public function monthsLeft(?CarbonInterface $today = null): ?int
    {
        if ($this->isFreeAgent()) {
            return null;
        }
        $today ??= today();
        if ($this->contract_ends_on?->lte($today)) {
            return 0;
        }
        $since = (int) $this->declared_on->diffInMonths($today, false);

        return max(0, $this->contract_months - max(0, $since));
    }

    /**
     * A member of the club ($by; null only for the demo seeder) confirms or rejects the player's current declaration.
     * Replaces the club's (or another club's) earlier decision about this player; writes audit_log.
     */
    public static function decide(Club $club, User $player, ValueSetting $settings, string $status, ?User $by): self
    {
        if (! in_array($status, [self::CONFIRMED, self::REJECTED], true)) {
            throw new InvalidArgumentException("Unknown decision [$status].");
        }
        if ($by !== null && (! $by->isMemberOf($club) || $by->isSuspended() || ! $club->isVerified())) {
            throw new AuthorizationException('Only members of the verified club decide.');
        }
        if ($settings->user_id !== $player->id || $settings->contract_months === null || $settings->contract_set_on === null) {
            throw new InvalidArgumentException('No contract status declared by this player.');
        }

        $row = self::where('player_user_id', $player->id)->first() ?? new self;
        $before = $row->exists ? clone $row : null;
        $row->forceFill([
            'player_user_id' => $player->id,
            'club_id' => $club->id,
            'by_team' => false,
            'club_name' => null,
            'team_decision_id' => null,
            'status' => $status,
            'contract_months' => $settings->contract_months,
            'declared_on' => $settings->contract_set_on->toDateString(),
            'contract_ends_on' => $settings->contract_months > 0 ? $settings->contractEndsOn()?->toDateString() : null,
            'decided_by' => $by?->id,
            'decided_at' => now(),
        ])->save();
        AuditLog::record($by, $status === self::CONFIRMED ? self::CONFIRMED_ACTION : self::REJECTED_ACTION, $row, ['club_id' => $club->id]);
        // The player's bell (decisions.md 2026-12-29); not for the demo seeder's decisions (no staff member).
        if ($by !== null) {
            ContractBells::decided($row, $before, $club);
        }

        return $row;
    }

    /**
     * The Contactfoot team (an active admin) confirms or rejects the player's current declaration for a club that is not
     * on Contactfoot ($clubName: the name typed on the latest season). Replaces any earlier decision; writes audit_log.
     */
    public static function decideByTeam(User $admin, User $player, ValueSetting $settings, string $clubName, string $status, AdminDecision $decision): self
    {
        if (! in_array($status, [self::CONFIRMED, self::REJECTED], true)) {
            throw new InvalidArgumentException("Unknown decision [$status].");
        }
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only an active admin decides for the Contactfoot team.');
        }
        if ($settings->user_id !== $player->id || $settings->contract_months === null || $settings->contract_set_on === null) {
            throw new InvalidArgumentException('No contract status declared by this player.');
        }

        $row = self::where('player_user_id', $player->id)->first() ?? new self;
        $row->forceFill([
            'player_user_id' => $player->id,
            'club_id' => null,
            'by_team' => true,
            'club_name' => $clubName,
            'team_decision_id' => $decision->id,
            'status' => $status,
            'contract_months' => $settings->contract_months,
            'declared_on' => $settings->contract_set_on->toDateString(),
            'contract_ends_on' => $settings->contract_months > 0 ? $settings->contractEndsOn()?->toDateString() : null,
            'decided_by' => $admin->id,
            'decided_at' => now(),
        ])->save();
        AuditLog::record($admin, $status === self::CONFIRMED ? self::CONFIRMED_ACTION : self::REJECTED_ACTION, $row, ['by_team' => true, 'decision_id' => $decision->id]);

        return $row;
    }
}
