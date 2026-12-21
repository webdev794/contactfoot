<?php

namespace App\Services\Scores;

use App\Models\FootballMatch;
use Illuminate\Support\Carbon;

/** Matches and scores entered by Contactfoot admins (App\Models\FootballMatch). */
class DatabaseScoresProvider implements ScoresProvider
{
    /** An upcoming match stays on the panel this long after its kick-off time, until an admin gives the score. */
    public const LATE_HOURS = 3;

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
        $live = FootballMatch::where('status', 'live')->orderBy('kickoff_at')->orderBy('id')->limit($limit)->get();
        $finished = FootballMatch::where('status', 'finished')->whereBetween('kickoff_at', [$from, $now])
            ->orderByDesc('kickoff_at')->orderByDesc('id')->limit($limit)->get();
        $upcoming = FootballMatch::whereIn('status', ['upcoming', 'postponed'])
            ->whereBetween('kickoff_at', [$now->copy()->subHours(self::LATE_HOURS), $to])
            ->orderBy('kickoff_at')->orderBy('id')->limit($limit)->get();

        return $live->concat($finished)->concat($upcoming)->take($limit)->map(fn (FootballMatch $m) => [
            'id' => $m->source.':'.$m->id,
            'competition' => $m->competition,
            'home' => $m->home_team,
            'away' => $m->away_team,
            'home_score' => $m->home_score,
            'away_score' => $m->away_score,
            'status' => $m->status,
            'minute' => $m->status === 'live' ? $m->minute : null,
            'kickoff_at' => $m->kickoff_at?->toIso8601String(),
            'example' => $m->is_example,
        ])->values()->all();
    }
}
