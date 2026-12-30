<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use App\Services\ContractBells;
use App\Services\ContractStatus;
use Database\Factories\CareerEntryFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A season (club), academy year, call-up or award. title = the player's "Details" line; season = "2025/26"
 * or "2019/2022" when it spans years. verification_level: declared | trial_day | club_confirmed.
 *
 * Administration part 3c (decisions.md 2026-12-28): verification_level is the level everyone reads (My career, My
 * estimated value, Compare players), worked out by refreshVerificationLevel(): "club_confirmed" while a confirmation of
 * the club named on the entry counts (CareerConfirmation::counts: unchanged entry, club verified and the only verified
 * club with that name), else "trial_day" while the Contactfoot team's check stands (team_checked_at, Administration ›
 * Career checks: markCheckedAtTrialDay / clearTrialDayCheck) or a check by the club that organised a trial day the
 * player was marked present at counts (TrialDayCareerCheck::counts, decisions.md 2026-12-30), else "declared". Any
 * change of what was checked (FACTS) makes the entry "declared" again: the check request, the team's check, the club's
 * decision and the trial day checks go.
 */
class CareerEntry extends Model
{
    /** @use HasFactory<CareerEntryFactory> */
    use HasFactory, ValidatesCodes;

    /** What a club or the team checks: changing any of these makes the entry "declared" again. */
    public const FACTS = ['year', 'season', 'type', 'club_name', 'title', 'matches', 'goals', 'assists'];

    protected $fillable = [
        'player_profile_id', 'year', 'season', 'type', 'club_name', 'title', 'matches', 'goals', 'assists',
    ];

    protected array $codeFields = [
        'type' => 'career_entry_types',
        'verification_level' => 'verification_levels',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'matches' => 'integer',
            'goals' => 'integer',
            'assists' => 'integer',
            'verification_requested_at' => 'datetime',
            'team_checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        $refresh = fn (CareerEntry $entry) => $entry->playerProfile?->refreshCompleteness();
        static::saved($refresh);
        static::deleted($refresh);
        // Free agents: a latest season naming another club may make the contract status wait for it (one bell to its staff).
        $bell = function (CareerEntry $entry) {
            if (in_array($entry->type, ContractStatus::CLUB_ENTRY_TYPES, true) && ($userId = $entry->playerProfile?->user_id)) {
                ContractBells::waitingFor($userId);
            }
        };
        static::saved($bell);
        static::deleted($bell);
        // What was checked is no longer what is shown: back to "declared", the check request and the team's check dropped.
        static::updating(function (CareerEntry $entry) {
            if ($entry->isDirty(self::FACTS)) {
                $entry->forceFill(['verification_level' => 'declared', 'verification_requested_at' => null, 'team_checked_at' => null]);
            }
        });
        // ... and the club's decision, made on the old version, goes too.
        static::updated(function (CareerEntry $entry) {
            if ($entry->wasChanged(self::FACTS)) {
                CareerConfirmation::where('career_entry_id', $entry->id)->delete();
                TrialDayCareerCheck::where('career_entry_id', $entry->id)->delete();
            }
        });
    }

    public function playerProfile(): BelongsTo
    {
        return $this->belongsTo(PlayerProfile::class);
    }

    /** The club's decision about this entry (Career confirmations), if any. */
    public function confirmation(): HasOne
    {
        return $this->hasOne(CareerConfirmation::class);
    }

    /** Checks made at trial days by the organising clubs (TrialDayCareerCheck). */
    public function trialDayChecks(): HasMany
    {
        return $this->hasMany(TrialDayCareerCheck::class);
    }

    /** The latest club check made at a trial day that counts now, with its event and club, or null. */
    public function countingTrialDayCheck(): ?TrialDayCareerCheck
    {
        return $this->trialDayChecks()->whereNull('undone_at')->with('registration.trialDay.club')->orderByDesc('checked_at')->orderByDesc('id')->get()
            ->first(fn (TrialDayCareerCheck $c) => $c->counts($this));
    }

    public function requestVerification(): void
    {
        $this->forceFill(['verification_requested_at' => now()])->save();
    }

    /**
     * Sets the level directly (tests and old demo data). The screens go through CareerConfirmation::decide and
     * markCheckedAtTrialDay / clearTrialDayCheck, which keep the level in step with the decisions.
     */
    public function setVerificationLevel(string $level): void
    {
        $this->forceFill(['verification_level' => $level])->save();
    }

    /** Short hash of what is checked: a club's decision applies only to the version it saw. */
    public function factsVersion(): string
    {
        return substr(sha1(json_encode([$this->id, ...array_map(fn (string $f) => $this->getAttribute($f), self::FACTS)]) ?: ''), 0, 16);
    }

    /**
     * Works the level out again from the decisions (see the class comment). $clubs: ContractStatus::verifiedClubsByKey(),
     * passed in when many entries are refreshed.
     *
     * @param  array<string, Club|null>|null  $clubs
     */
    public function refreshVerificationLevel(?array $clubs = null): void
    {
        $confirmation = $this->confirmation()->first();
        $level = match (true) {
            $confirmation !== null && $confirmation->counts($this, $clubs) => 'club_confirmed',
            $this->team_checked_at !== null, $this->countingTrialDayCheck() !== null => 'trial_day',
            default => 'declared',
        };
        if ($this->verification_level !== $level) {
            $this->forceFill(['verification_level' => $level])->save();
        }
    }

    /** The Contactfoot team checked the entry at a trial day (Administration › Career checks). Writes audit_log. */
    public function markCheckedAtTrialDay(User $admin): void
    {
        $this->teamCheck($admin, true);
    }

    /** The team's check taken away: back to "declared" (unless the club's confirmation counts). Writes audit_log. */
    public function clearTrialDayCheck(User $admin): void
    {
        $this->teamCheck($admin, false);
    }

    private function teamCheck(User $admin, bool $checked): void
    {
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only an active admin checks career entries.');
        }
        $this->forceFill(['team_checked_at' => $checked ? now() : null])->save();
        $this->refreshVerificationLevel();
        AuditLog::record($admin, $checked ? 'career.trial_day_checked' : 'career.trial_day_removed', $this);
    }

    /** A club season or development year: the club named on it can confirm it. */
    public function namesAClub(): bool
    {
        return in_array($this->type, ContractStatus::CLUB_ENTRY_TYPES, true);
    }
}
