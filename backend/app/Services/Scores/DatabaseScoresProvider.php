<?php

namespace App\Services\Scores;

use App\Models\FootballMatch;
use Illuminate\Support\Carbon;

/** Matches and scores entered by Contactfoot admins (App\Models\FootballMatch). */
class DatabaseScoresProvider implements ScoresProvider
{
    /** An upcoming match stays on the panel this long after its kick-off time, until an admin gives the score. */
    public const LATE_HOURS = 3;

    /**
     * B113: a match still "live" this long after its kick-off was left so by an admin. It is no longer shown as live: it
     * moves to the recent results with the display status "unconfirmed" ("Score to be confirmed"), and leaves the panel
     * with them after scores.days_back days.
     */
    public const LIVE_HOURS = 3;

    public function name(): string
    {
        return 'database';
    }

    public function available(): bool
    {
        return true;
    }

    public function matches(Carbon $from, Carbon $to, int $limit): array
    {
        $now = now();
        $liveFrom = $now->copy()->subHours(self::LIVE_HOURS);
        $live = FootballMatch::where('status', 'live')->where('kickoff_at', '>=', $liveFrom)
            ->orderBy('kickoff_at')->orderBy('id')->limit($limit)->get();
        // Finished matches and stale "live" ones (B113), newest kick-off first.
        $finished = FootballMatch::where(fn ($q) => $q->where('status', 'finished')->orWhere(fn ($q) => $q->where('status', 'live')->where('kickoff_at', '<', $liveFrom)))
            ->whereBetween('kickoff_at', [$from, $now])
            ->orderByDesc('kickoff_at')->orderByDesc('id')->limit($limit)->get();
        $upcoming = FootballMatch::whereIn('status', ['upcoming', 'postponed'])
            ->whereBetween('kickoff_at', [$now->copy()->subHours(self::LATE_HOURS), $to])
            ->orderBy('kickoff_at')->orderBy('id')->limit($limit)->get();

        return $live->concat($finished)->concat($upcoming)->take($limit)->map(fn (FootballMatch $m) => [
            'id' => $m->source.':'.$m->id,
            // "unconfirmed" is a display status only (B113), never stored.
            'competition' => $m->competition,
            'home' => $m->home_team,
            'away' => $m->away_team,
            'home_score' => $m->home_score,
            'away_score' => $m->away_score,
            'status' => $this->isStale($m, $liveFrom) ? 'unconfirmed' : $m->status,
            'minute' => $m->status === 'live' && ! $this->isStale($m, $liveFrom) ? $m->minute : null,
            'kickoff_at' => $m->kickoff_at?->toIso8601String(),
            'example' => $m->is_example,
        ])->values()->all();
    }

    private function isStale(FootballMatch $m, Carbon $liveFrom): bool
    {
        return $m->status === 'live' && $m->kickoff_at !== null && $m->kickoff_at->lt($liveFrom);
    }
}
