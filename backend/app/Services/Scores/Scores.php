<?php

namespace App\Services\Scores;

use Illuminate\Support\Facades\Cache;

/**
 * Entry point for the Scores panel: the provider chosen in config/scores.php, or the admins' scores (database) while
 * that provider is not available. Answers from an outside provider are cached (shared hosting: few outside calls).
 */
class Scores
{
    /** @var array<string, ScoresProvider> */
    private array $providers;

    public function __construct()
    {
        $this->providers = ['database' => new DatabaseScoresProvider, 'api' => new ApiScoresProvider];
    }

    /** Adds a provider under a name (a future data feed, or a fake one in tests). */
    public function extend(string $name, ScoresProvider $provider): void
    {
        $this->providers[$name] = $provider;
    }

    /** The provider in use: the configured one when available, else the database. */
    public function provider(): ScoresProvider
    {
        $chosen = $this->providers[(string) config('scores.provider', 'database')] ?? null;

        return $chosen !== null && $chosen->available() ? $chosen : $this->providers['database'];
    }

    /**
     * Matches for the panel and the provider they come from.
     *
     * @return array{provider: string, matches: list<array<string, mixed>>}
     */
    public function board(): array
    {
        $provider = $this->provider();
        $read = fn () => $provider->matches(
            now()->subDays(max(0, (int) config('scores.days_back', 7))),
            now()->addDays(max(0, (int) config('scores.days_ahead', 14))),
            max(1, (int) config('scores.max', 12)),
        );
        $matches = $provider->name() === 'database'
            ? $read()
            : Cache::remember('scores.board.'.$provider->name(), now()->addMinutes(max(1, (int) config('scores.cache_minutes', 5))), $read);

        return ['provider' => $provider->name(), 'matches' => $matches];
    }
}
