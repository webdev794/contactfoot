<?php

/*
| Football › News and scores: where the Scores panel gets its matches (App\Services\Scores\Scores).
| - "database": matches and scores entered by Contactfoot admins (App\Models\FootballMatch, audit_log). The admin
|   screen comes with the Administration page. Default until the client chooses a scores data provider.
| - "api": a licensed live-scores data feed. Not built yet: the client has not chosen a provider or opened an account
|   (notes/requirements.md, "Live scores"). While selected but not available, the panel falls back to "database".
|   To add one: implement App\Services\Scores\ScoresProvider (read the provider's API with Laravel's Http client,
|   cache the answer for cache_minutes so a shared host makes few calls, or import into football_matches from a
|   scheduled command run by cron `schedule:run`), register it in Scores, then set SCORES_PROVIDER and its keys in .env.
*/
return [
    'provider' => env('SCORES_PROVIDER', 'database'),

    // Matches shown: live ones, finished ones from the last days_back days, upcoming ones in the next days_ahead days.
    'days_back' => (int) env('SCORES_DAYS_BACK', 7),
    'days_ahead' => (int) env('SCORES_DAYS_AHEAD', 14),
    'max' => (int) env('SCORES_MAX', 12),

    // How long an outside provider's answer is kept before asking again (minutes). Not used by "database".
    'cache_minutes' => (int) env('SCORES_CACHE_MINUTES', 5),

    'api' => [
        'url' => env('SCORES_API_URL'),
        'key' => env('SCORES_API_KEY'),
        // Competitions to show, as the provider names them (comma-separated), once the client lists them.
        'competitions' => array_values(array_filter(array_map('trim', explode(',', (string) env('SCORES_API_COMPETITIONS', ''))))),
    ],
];
