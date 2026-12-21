<?php

namespace App\Services\Scores;

use Illuminate\Support\Carbon;

/**
 * One source of matches for the Scores panel (see config/scores.php). Every provider returns the same shape, so the
 * page never knows where scores come from.
 *
 * A match: [
 *   'id' => string (unique across providers, e.g. "admin:12"), 'competition' => ?string,
 *   'home' => string, 'away' => string, 'home_score' => ?int, 'away_score' => ?int,
 *   'status' => match_statuses code (upcoming | live | finished | postponed), 'minute' => ?int (live only),
 *   'kickoff_at' => ?string (ISO 8601), 'example' => bool (demo row of the test site),
 * ]
 */
interface ScoresProvider
{
    /** Provider name, as in config('scores.provider'). */
    public function name(): string;

    /** False while the provider can't be used (e.g. no account or key yet). */
    public function available(): bool;

    /**
     * Live matches, finished ones that kicked off since $from, and upcoming or postponed ones until $to:
     * live first, then finished (latest first), then upcoming (soonest first). At most $limit.
     *
     * @return list<array<string, mixed>>
     */
    public function matches(Carbon $from, Carbon $to, int $limit): array;
}
