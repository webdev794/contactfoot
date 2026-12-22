<?php

namespace App\Services;

use App\Http\Controllers\CareerController;
use App\Models\CareerEntry;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;

/**
 * Data › "My estimated value": a transparent, RULE-BASED estimate (not AI, Q15), computed when the page is opened and
 * never stored or shown to anyone but the player (and a consented guardian of an under-18, ValueController).
 *
 * Formula: the prototype's (contactfoot-prototype-2026-12-14.html, estValue): base value of the league level
 * (config/estimated_value.php, placeholders) × age × playing time × goals + assists per match × contract time left ×
 * data reliability × virtual trial score, with a range around it that narrows as the data gets checked.
 * Real data only: a factor without data is neutral (×1) and says so; nothing is ever made up.
 * - age: from the date of birth (My passport);
 * - goals + assists per match: the most recent season / academy year with matches in My career (not for goalkeepers);
 * - data reliability: the best check level of the career entries (declared / checked at a trial day / confirmed by the
 *   club, set by clubs or Contactfoot, never by the player); the range is wider while the passport is under 50 %;
 * - virtual trial score: virtual trials are not scored (Q15: no AI scoring), so it stays neutral;
 * - league level, playing time, months left on contract: the player's own settings (ValueSetting).
 * Money: no figure in euros or CFA francs for an under-18 or a player without a date of birth (decisions.md).
 */
class EstimatedValue
{
    /** Age bands: [up to this age, factor] (prototype). */
    public const AGE_FACTORS = [[17, 1.3], [21, 1.25], [25, 1.0], [28, 0.8], [31, 0.55], [PHP_INT_MAX, 0.35]];

    /** Contract months left: [under this many months, factor] (prototype). */
    public const CONTRACT_FACTORS = [[6, 0.65], [12, 0.8], [24, 0.95], [PHP_INT_MAX, 1.05]];

    /** Check level => [factor, half width of the range] (prototype VER). */
    public const RELIABILITY = [
        'declared' => [0.85, 0.35],
        'trial_day' => [1.0, 0.25],
        'club_confirmed' => [1.1, 0.15],
    ];

    /** Passport completeness under this % widens the range by RANGE_WIDER_INCOMPLETE. */
    public const COMPLETE_ENOUGH = 50;

    public const RANGE_WIDER_INCOMPLETE = 0.10;

    /** Tips "to raise my value" thresholds (prototype). */
    public const LOW_PLAYING_TIME = 60;

    public const SHORT_CONTRACT_MONTHS = 12;

    /** Years shown in the projection at the same level. */
    public const PROJECTION_YEARS = [0, 1, 2];

    /**
     * Everything the page shows about this player's estimate.
     *
     * @return array<string, mixed>
     */
    public static function for(User $player): array
    {
        $profile = $player->playerProfile()->first();
        $settings = ValueSetting::where('user_id', $player->id)->first();

        $age = $profile?->age;
        $level = $settings?->league_level;
        $playing = $settings?->playing_time_pct;
        $months = $settings?->monthsLeft();
        $stats = self::stats($profile);
        $goalkeeper = $profile?->position === 'goalkeeper';
        [$reliability, $checked, $entries] = self::reliability($profile);
        $completeness = $profile?->completeness ?? 0;

        // No money figure for an under-18, nor without a date of birth (the player could be under 18).
        $moneyHidden = match (true) {
            $age === null => 'no_birth_date',
            $age < User::ADULT_AGE => 'minor',
            default => null,
        };
        $base = $level !== null ? (int) config('estimated_value.base_eur.'.$level) : null;

        $factor = fn (?int $forAge) => [
            'age' => $forAge === null ? 1.0 : self::band(self::AGE_FACTORS, $forAge, true),
            'playing_time' => $playing === null ? 1.0 : round(0.6 + min(100, $playing) / 100 * 0.6, 2),
            'goals_assists' => ($stats === null || $goalkeeper) ? 1.0 : round(0.85 + min(1, $stats['per_match']) * 0.5, 2),
            'contract' => $months === null ? 1.0 : self::band(self::CONTRACT_FACTORS, $months, false),
            'reliability' => self::RELIABILITY[$reliability][0],
            'virtual_trial' => 1.0,
        ];
        $multipliers = $factor($age);
        $width = self::RELIABILITY[$reliability][1] + ($completeness < self::COMPLETE_ENOUGH ? self::RANGE_WIDER_INCOMPLETE : 0);
        $mid = fn (array $f) => $base * array_product($f);

        $factors = [
            ['key' => 'league', 'state' => $base === null ? 'missing' : 'data', 'value' => null, 'params' => ['level' => $level]],
            ['key' => 'age', 'state' => $age === null ? 'neutral' : 'data', 'value' => $multipliers['age'], 'params' => ['age' => $age]],
            ['key' => 'playing_time', 'state' => $playing === null ? 'neutral' : 'data', 'value' => $multipliers['playing_time'], 'params' => ['pct' => $playing]],
            ['key' => 'goals_assists', 'state' => $goalkeeper ? 'goalkeeper' : ($stats === null ? 'neutral' : 'data'), 'value' => $multipliers['goals_assists'], 'params' => $stats ?? []],
            ['key' => 'contract', 'state' => $months === null ? 'neutral' : 'data', 'value' => $multipliers['contract'], 'params' => ['months' => $months]],
            ['key' => 'reliability', 'state' => 'data', 'value' => $multipliers['reliability'], 'params' => [
                'level' => $reliability, 'checked' => $checked, 'entries' => $entries, 'completeness' => $completeness,
            ]],
            ['key' => 'virtual_trial', 'state' => 'neutral', 'value' => $multipliers['virtual_trial'], 'params' => []],
        ];

        $money = $moneyHidden === null && $base !== null;
        $value = $money ? $mid($multipliers) : null;

        return [
            'money' => $money,
            'money_hidden' => $moneyHidden,
            'level' => $level,
            'base_eur' => $moneyHidden === null ? $base : null,
            'factors' => $factors,
            'mid_eur' => $value === null ? null : self::round($value, 100),
            'low_eur' => $value === null ? null : self::round($value * (1 - $width), 100),
            'high_eur' => $value === null ? null : self::round($value * (1 + $width), 100),
            'mid_xof' => $value === null ? null : self::round($value * (float) config('estimated_value.eur_to_xof'), 1000),
            'range_pct' => (int) round($width * 100),
            'reliability' => $reliability,
            'projection' => $money ? array_map(fn (int $years) => [
                'years' => $years,
                'eur' => self::round($mid($factor($age + $years)), 100),
            ], self::PROJECTION_YEARS) : null,
            'tips' => self::tips($level, $age, $playing, $months, $stats, $goalkeeper, $reliability, $entries, $completeness),
        ];
    }

    /**
     * Goals + assists per match of the most recent season or academy year with matches (My career), or null.
     *
     * @return array{per_match: float, goals: int, assists: int, matches: int, year: int, end_year: int|null, club: string, level: string}|null
     */
    public static function stats(?PlayerProfile $profile): ?array
    {
        if (! $profile) {
            return null;
        }
        /** @var CareerEntry|null $entry */
        $entry = $profile->careerEntries()->reorder()
            ->whereIn('type', ['season', 'academy'])->where('matches', '>', 0)
            ->where(fn ($q) => $q->whereNotNull('goals')->orWhereNotNull('assists'))
            ->orderByDesc('year')->orderByDesc('id')->first();
        if (! $entry) {
            return null;
        }
        $goals = (int) $entry->goals;
        $assists = (int) $entry->assists;

        return [
            'per_match' => round(($goals + $assists) / $entry->matches, 2),
            'goals' => $goals,
            'assists' => $assists,
            'matches' => (int) $entry->matches,
            'year' => (int) $entry->year,
            'end_year' => CareerController::endYear($entry),
            'club' => $entry->club_name,
            // Check level of this entry (Compare players shows it under the season).
            'level' => $entry->verification_level ?? 'declared',
        ];
    }

    /**
     * Best check level of the career entries (nothing checked, or no entries: "declared"), with the number of
     * checked entries and of all entries.
     *
     * @return array{0: string, 1: int, 2: int}
     */
    public static function reliability(?PlayerProfile $profile): array
    {
        if (! $profile) {
            return ['declared', 0, 0];
        }
        $levels = $profile->careerEntries()->reorder()->pluck('verification_level')->map(fn ($l) => $l ?? 'declared');
        $level = match (true) {
            $levels->contains('club_confirmed') => 'club_confirmed',
            $levels->contains('trial_day') => 'trial_day',
            default => 'declared',
        };

        return [$level, $levels->reject(fn ($l) => $l === 'declared')->count(), $levels->count()];
    }

    /** Factor of the first band the value falls in ($inclusive: "up to", else "under"). */
    private static function band(array $bands, int $value, bool $inclusive): float
    {
        foreach ($bands as [$limit, $factor]) {
            if ($inclusive ? $value <= $limit : $value < $limit) {
                return $factor;
            }
        }

        return 1.0;
    }

    private static function round(float $value, int $step): int
    {
        return (int) (round($value / $step) * $step);
    }

    /**
     * "To raise my value": only from the factors that are weak or missing for this player.
     *
     * @return list<array{key: string, params: array<string, mixed>}>
     */
    private static function tips(?string $level, ?int $age, ?int $playing, ?int $months, ?array $stats, bool $goalkeeper, string $reliability, int $entries, int $completeness): array
    {
        $tips = [];
        if ($level === null) {
            $tips[] = ['key' => 'league', 'params' => []];
        }
        if ($age === null) {
            $tips[] = ['key' => 'birth_date', 'params' => []];
        }
        if ($playing === null || $months === null) {
            $tips[] = ['key' => 'settings', 'params' => []];
        }
        if ($playing !== null && $playing < self::LOW_PLAYING_TIME) {
            $tips[] = ['key' => 'playing_time', 'params' => []];
        }
        if ($stats === null && ! $goalkeeper) {
            $tips[] = ['key' => 'career_stats', 'params' => []];
        }
        if ($reliability === 'declared') {
            $tips[] = ['key' => $entries > 0 ? 'check' : 'check_no_entries', 'params' => []];
        }
        if ($months !== null && $months < self::SHORT_CONTRACT_MONTHS) {
            $tips[] = ['key' => 'contract', 'params' => []];
        }
        if ($completeness < self::COMPLETE_ENOUGH) {
            $tips[] = ['key' => 'passport', 'params' => ['pct' => $completeness]];
        }

        return $tips;
    }
}
