<?php

namespace App\Services\Scores;

use Illuminate\Support\Carbon;

/**
 * Placeholder for a licensed live-scores data feed (config scores.api). Not built: the client has not chosen a
 * provider or opened an account yet (notes/requirements.md). It reports itself unavailable, so the Scores panel keeps
 * using the scores entered by admins. When the provider is known, read its API here (Laravel Http client, results in
 * the same shape as ScoresProvider, cached by Scores) and return true from available() once url and key are set.
 */
class ApiScoresProvider implements ScoresProvider
{
    public function name(): string
    {
        return 'api';
    }

    public function available(): bool
    {
        return false;
    }

    public function matches(Carbon $from, Carbon $to, int $limit): array
    {
        return [];
    }
}
