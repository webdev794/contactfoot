<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use App\Services\ContractBells;
use App\Services\ContractStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Data › "My estimated value": the player's own settings (one row per account). Private: only the value page reads
 * it, for the player and a consented guardian of an under-18 (ValueController). Never put it in another page's props.
 * One exception, by the player's explicit choice (contract_visible_to_clubs, off by default): the contract status
 * (months left, or free agent) is shown to verified clubs in Data › "Compare players" and "Free agents", adults with a
 * date of birth only, and only once the player's current club has confirmed it (App\Services\ContractStatus).
 *
 * contract_months is what the player typed on contract_set_on; monthsLeft() counts it down month by month, so the
 * figure does not stay at "12 months" for ever. A new figure is a new declaration: the club's confirmation of the
 * previous one is removed (saved hook below).
 */
class ValueSetting extends Model
{
    use ValidatesCodes;

    public const MAX_CONTRACT_MONTHS = 72;

    public const PLAYING_TIME_STEP = 5;

    protected $fillable = ['user_id', 'league_level', 'playing_time_pct', 'contract_months', 'contract_set_on', 'contract_visible_to_clubs'];

    protected array $codeFields = ['league_level' => 'value_league_levels'];

    protected function casts(): array
    {
        return [
            'playing_time_pct' => 'integer',
            'contract_months' => 'integer',
            'contract_set_on' => 'date',
            'contract_visible_to_clubs' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Free agents: changing the declaration (months or the day they were given) resets the club's confirmation.
        static::saved(function (ValueSetting $settings) {
            if (! $settings->wasRecentlyCreated && $settings->wasChanged(['contract_months', 'contract_set_on'])) {
                ContractConfirmation::where('player_user_id', $settings->user_id)->delete();
            }
            // A status now waiting for the current club: one bell to its staff (decisions.md 2026-12-29).
            ContractBells::waitingFor($settings->user_id);
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The day the contract ends: the day the months were given plus those months, on the last day of a shorter month
     * (31 January + 1 month = 28 February). Free agents' "Contract confirmations" store it (ContractConfirmation).
     */
    public function contractEndsOn(): ?CarbonInterface
    {
        return $this->contract_months === null || $this->contract_set_on === null
            ? null : $this->contract_set_on->copy()->addMonthsNoOverflow($this->contract_months);
    }

    /**
     * Months left on the contract today, counted down month by month from the day they were given; 0 from the day the
     * contract ends (B145: also at the end of a shorter month), never below 0; null when not given.
     */
    public function monthsLeft(?CarbonInterface $today = null): ?int
    {
        if ($this->contract_months === null) {
            return null;
        }
        $today ??= today();
        if ($this->contractEndsOn()?->lte($today)) {
            return 0;
        }
        $since = $this->contract_set_on ? (int) $this->contract_set_on->diffInMonths($today, false) : 0;

        return max(0, $this->contract_months - max(0, $since));
    }

    /**
     * The contract status given is out of date (B136, Free agents): the months have all been counted down (the contract
     * may have been renewed: no "free agent" declaration), or a free agent status (0) was given more than
     * ContractStatus::FREE_AGENT_VALID_MONTHS ago. My estimated value then asks for the months left now.
     */
    public function contractRanOut(?CarbonInterface $today = null): bool
    {
        return $this->contract_months !== null && ContractStatus::isOutOfDate($this, $today);
    }

    /**
     * Whether this passport may show its contract status to clubs at all: adults with a date of birth (an under-18's
     * contract is never shown, and without a date of birth the player could be under 18).
     */
    public static function shareableFor(?PlayerProfile $profile): bool
    {
        return $profile?->date_of_birth !== null && ! $profile->isMinor();
    }
}
