<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Data › "My estimated value": the player's own settings (one row per account). Private: only the value page reads
 * it, for the player and a consented guardian of an under-18 (ValueController). Never put it in another page's props.
 * One exception, by the player's explicit choice (contract_visible_to_clubs, off by default): the months left on the
 * contract are shown to verified clubs in Data › "Compare players" (adults with a date of birth only, contractForClubs).
 *
 * contract_months is what the player typed on contract_set_on; monthsLeft() counts it down month by month, so the
 * figure does not stay at "12 months" for ever.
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Months left on the contract today (never below 0); null when not given. */
    public function monthsLeft(?CarbonInterface $today = null): ?int
    {
        if ($this->contract_months === null) {
            return null;
        }
        $today ??= today();
        $since = $this->contract_set_on ? (int) $this->contract_set_on->diffInMonths($today, false) : 0;

        return max(0, $this->contract_months - max(0, $since));
    }

    /**
     * The months the player gave have all been counted down (B136): no longer a current figure. Only a 0 the player typed
     * means "free agent"; My estimated value asks for the months left now.
     */
    public function contractRanOut(?CarbonInterface $today = null): bool
    {
        return $this->contract_months > 0 && $this->monthsLeft($today) === 0;
    }

    /**
     * What a verified club may see of this player's contract (Data › Compare players): 'minor' for an under-18 or a
     * player without a date of birth (never shown), 'not_shared' unless the player chose to show it, else 'not_given',
     * 'out_of_date' when the months the player gave have all been counted down (B136: that is no "free agent" declaration,
     * the contract may have been renewed), or 'months' with the months left (0 only when the player typed 0 = free
     * agent). Never reveals whether a hidden setting exists.
     *
     * @return array{state: string, months: int|null}
     */
    public static function contractForClubs(?self $settings, ?PlayerProfile $profile): array
    {
        if ($profile?->date_of_birth === null || $profile->isMinor()) {
            return ['state' => 'minor', 'months' => null];
        }
        if (! $settings?->contract_visible_to_clubs) {
            return ['state' => 'not_shared', 'months' => null];
        }
        $months = $settings->monthsLeft();

        return match (true) {
            $months === null => ['state' => 'not_given', 'months' => null],
            $settings->contractRanOut() => ['state' => 'out_of_date', 'months' => null],
            default => ['state' => 'months', 'months' => $months],
        };
    }
}
