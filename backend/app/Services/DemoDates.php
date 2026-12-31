<?php

namespace App\Services;

use App\Exceptions\OfferNotPublishable;
use App\Exceptions\ScholarshipRefused;
use App\Exceptions\TrialActionRefused;
use App\Exceptions\TrialDayRefused;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\FootballMatch;
use App\Models\NewsArticle;
use App\Models\Offer;
use App\Models\Scholarship;
use App\Models\ScholarshipApplication;
use App\Models\TrialDay;
use App\Models\User;
use App\Models\VirtualTrial;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Deadlines of the demo data (DemoSeeder) and the test-site-only refresh that keeps them open (B57,
 * `php artisan demo:refresh-dates`, also run by /_deploy when "Also add the demo data" is ticked).
 *
 * The seeder puts every demo deadline at today + the days below; refresh() moves the demo rows that are
 * behind back to today + the same days, so the demo stays usable for months after each run.
 *
 * Demo rows only, found by what the seeder creates:
 * - offers: a demo club (name + country below, and every member is a demo account) with created_by null
 *   (the seeder's offers), same role/type/position; the Étoile de Kribi draft by newclub@example.com;
 * - virtual trials: the first trial with the demo title in a demo club, created by nobody or a demo account;
 * - scholarships: is_demo, no club; demo accounts' tracker rows that still carry the copied deadline;
 * - club scholarships: is_demo, the demo institution, in a demo club (My space › Scholarships for clubs);
 * - trial days: is_example, with the demo title, in a demo club (Football › Trial days);
 * - web offers: is_example, source web, the demo organisation (WebOfferExamplesSeeder, decisions.md 2026-12-31).
 * Offers posted through the site, even by club@example.com, are never touched.
 *
 * Safety: deadlines only move forward (idempotent: a second run the same day changes nothing). Rows are saved
 * one by one through Eloquent, so the publishing rules run again (Offer/VirtualTrial saving hooks: verified
 * club, free declaration). Hidden or removed offers and offers with an open report are left as they are, and
 * a closed offer or trial stays closed (only its deadline moves, so the club can reopen it).
 */
class DemoDates
{
    /** Accounts DemoSeeder creates; a demo club has no member outside this list. */
    public const ACCOUNTS = [
        'admin@example.com', 'test@example.com', 'minor@example.com', 'guardian@example.com', 'ward@example.com',
        'awa.diallo@example.com', 'samuel.owusu@example.com', 'chinedu.okafor@example.com', 'ousmane.camara@example.com',
        'coach@example.com', 'club@example.com', 'newclub@example.com', 'academy@example.com', 'agent@example.com',
        'scout@example.com', 'photographer@example.com', 'sponsor@example.com', 'parent@example.com',
    ];

    /** Published demo offers: club => [country, role, type, position, closes in days, "New": published days ago or null]. */
    public const OFFERS = [
        'FC Rivière-Nord' => ['BE', 'player', 'trial', 'attacking_midfielder', 270, 1],
        'Atlas Union FC' => ['MA', 'player', 'pro_contract', 'attacking_midfielder', 222, null],
        'Académie Horizon' => ['PT', 'player', 'academy_place', 'striker', 261, null],
        'SK Nordvik' => ['NO', 'player', 'pro_contract', 'centre_back', 198, null],
        'EC Litoral' => ['BR', 'player', 'trial', 'winger', 249, null],
        'Union Saint-Clair' => ['FR', 'coach', 'coaching_job', 'assistant_coach', 246, 2],
        'FC Lysa Féminines' => ['FR', 'player', 'trial', 'striker', 306, null],
        'Al-Sahel SC' => ['QA', 'player', 'pro_contract', 'winger', 228, null],
        'Académie Horizon Féminine' => ['PT', 'player', 'academy_place', 'midfielder', 354, null],
        'Lakeshore United' => ['US', 'player', 'trial', 'goalkeeper', 267, null],
        'Harbour City FC' => ['AU', 'player', 'pro_contract', 'centre_back', 273, null],
        'Atlético Mareval' => ['ES', 'coach', 'coaching_job', 'fitness_coach', 192, null],
        'Simba Nova SC' => ['TZ', 'coach', 'coaching_job', 'goalkeeping_coach', 195, null],
    ];

    /** The draft of the club waiting for verification: [club, country, role, type, position, closes in days, creator]. */
    public const DRAFT = ['Étoile de Kribi', 'CM', 'player', 'trial', 'right_back', 300, 'newclub@example.com'];

    /** The reported (hidden) offer: seeded only, never refreshed. */
    public const REPORTED_OFFER_DAYS = 216;

    /** Virtual trials: club => [country, title, closes in days]. */
    public const TRIALS = [
        'Académie Horizon' => ['PT', 'U19 virtual trial, outfield players', 285],
        'FC Rivière-Nord' => ['BE', 'Strikers aged 18 to 23', 240],
        'Lakeshore United' => ['US', 'Goalkeepers', 321],
    ];

    /** Demo scholarships: institution => closes in days. */
    public const SCHOLARSHIPS = [
        'Lakeshore State University' => 214,
        'Prairie Valley College' => 200,
        'Northern Lakes University' => 254,
    ];

    /** Demo scholarships posted by demo clubs (My space › Scholarships for clubs): institution => [club, club country, closes in days]. */
    public const CLUB_SCHOLARSHIPS = [
        'Maple Crest University' => ['FC Rivière-Nord', 'BE', 232],
        'Silver Pine College' => ['Académie Horizon', 'PT', 276],
    ];

    /** Example news (Football › News and scores, is_example): English title => published this many hours ago. */
    public const NEWS = [
        'West African academies placed a record number of players in Europe this season' => 2,
        'Winter window: what second-tier clubs want most' => 4,
        'CAF B licence: upcoming course dates in six countries' => 6,
        'Nordic clubs open pre-season trials from January' => 26,
        'Domestic leagues: top scorers at mid-season' => 30,
        'How to read a pro contract offer before you sign' => 50,
    ];

    /**
     * Example matches (is_example): "home|away" => [status, home score, away score, minute, kick-off in minutes from now
     * (negative = past)]. The upcoming one kicks off at 19:00 UTC the next day.
     */
    public const MATCHES = [
        'Union Saint-Clair|FC Rivière-Nord' => ['finished', 2, 1, null, -20 * 60],
        'Atlas Union FC|Simba Nova SC' => ['live', 1, 1, 67, -70],
        'Académie Horizon U19|EC Litoral U19' => ['finished', 3, 0, null, -45 * 60],
        'SK Nordvik|Kristall FK' => ['upcoming', null, null, null, null],
    ];

    /**
     * Example trial days (Football › Trial days, is_example): title => [club, club country, event country, city, in days,
     * start time, position, age min, age max, places]. Kept in the future by refresh() unless the club cancelled one or
     * it was hidden or removed.
     */
    public const TRIAL_DAYS = [
        'U17–U21 trial day' => ['Académie Horizon', 'PT', 'SN', 'Dakar', 10, '09:00', null, 15, 20, 40],
        'Pro player trial day' => ['FC Rivière-Nord', 'BE', 'CI', 'Abidjan', 17, '08:30', null, 18, 24, 30],
        'Goalkeeper camp' => ['Lakeshore United', 'US', 'NG', 'Lagos', 42, '10:00', 'goalkeeper', 17, 23, 12],
        // Football › Women's football: a women's football trial day (is_womens), added by DemoSeeder::womensFootball().
        "Women's football trial day" => ['FC Lysa Féminines', 'FR', 'GH', 'Accra', 31, '09:30', null, 17, 25, 30],
    ];

    /** The example trial day of Football › Women's football (key of TRIAL_DAYS). */
    public const WOMENS_TRIAL_DAY = "Women's football trial day";

    /**
     * Example "Found on the web" offers (decisions.md 2026-12-31; WebOfferExamplesSeeder, "Example" tag): organisation =>
     * [link on example.com, role, type, position, country, city, level, age min, age max, closes in days, requirement,
     * description]. Kept open by refresh() while the team has not changed, taken off or removed them.
     */
    public const WEB_OFFERS = [
        'Harbourside Athletic' => [
            'https://example.com/jobs/harbourside-athletic-striker-trial', 'player', 'trial', 'striker', 'PT', 'Braga', 'third_tier', 18, 23, 58, null,
            "Two days of training and a friendly match for strikers aged 18 to 23.\nRead the full announcement and apply on the club's own page.",
        ],
        'Lakeview Football Academy' => [
            'https://example.com/careers/lakeview-assistant-coach', 'coach', 'coaching_job', 'assistant_coach', 'KE', 'Nairobi', 'academy', null, null, 44, 'CAF B licence',
            "Assistant coach for the U17 and U19 teams: training sessions, match analysis and follow-up of the players.\nFull-time, starting in March.",
        ],
    ];

    /** Example news and matches are moved again only when this many hours behind (a second run changes nothing). */
    public const EXAMPLE_SLACK_HOURS = 12;

    public static function exampleKickoff(?int $minutes): Carbon
    {
        return $minutes === null ? now()->addDay()->setTime(19, 0) : now()->addMinutes($minutes)->startOfMinute();
    }

    /** Same rule as the "Also add the demo data" option of /_deploy and DatabaseSeeder: never on the live site. */
    public static function allowed(): bool
    {
        return ! app()->environment('production');
    }

    public static function deadline(int $days): Carbon
    {
        return today()->addDays($days);
    }

    /**
     * Moves the demo deadlines forward. Returns readable lines for the console / deploy page.
     *
     * @return list<string>
     *
     * @throws RuntimeException on the live site
     */
    public static function refresh(): array
    {
        if (! self::allowed()) {
            throw new RuntimeException('Refused: demo dates are refreshed only on the test site (APP_ENV is production).');
        }

        $offers = ['moved' => 0, 'reopened' => 0, 'unchanged' => 0, 'kept' => 0];
        $notes = [];
        foreach (self::OFFERS as $name => [$country, $role, $type, $position, $days, $newDaysAgo]) {
            foreach (self::demoOffers($name, $country, $role, $type, $position, null) as $offer) {
                self::refreshOffer($offer, $days, $newDaysAgo, $offers, $notes);
            }
        }
        [$name, $country, $role, $type, $position, $days, $creator] = self::DRAFT;
        foreach (self::demoOffers($name, $country, $role, $type, $position, $creator) as $offer) {
            self::refreshOffer($offer, $days, null, $offers, $notes);
        }

        $trials = ['moved' => 0, 'unchanged' => 0, 'kept' => 0];
        foreach (self::TRIALS as $name => [$country, $title, $days]) {
            // Only the seeded trial: the first one with the demo title in each demo club. A trial the club posts later
            // through the site, even by club@example.com with the same title, keeps its own deadline (B59).
            $trialRows = collect(self::demoClubIds($name, $country))->map(fn (int $clubId) => VirtualTrial::where('club_id', $clubId)
                ->where('title', $title)->orderBy('id')->first())
                ->filter(fn (?VirtualTrial $t) => $t !== null && ($t->created_by === null || in_array((int) $t->created_by, self::demoUserIds(), true)));
            foreach ($trialRows as $trial) {
                $target = self::deadline($days);
                if ($trial->deadline !== null && $trial->deadline->gte($target)) {
                    $trials['unchanged']++;

                    continue;
                }
                try {
                    $trial->deadline = $target;
                    $trial->save(); // a published trial re-checks the publishing rules
                    $trials['moved']++;
                } catch (TrialActionRefused|ValidationException $e) { // e.g. club no longer verified (B58)
                    $trials['kept']++;
                    $notes[] = "Virtual trial #{$trial->id} ($name) kept: ".self::reason($e);
                }
            }
        }

        $scholarships = ['moved' => 0, 'unchanged' => 0, 'tracked' => 0];
        foreach (self::SCHOLARSHIPS as $institution => $days) {
            foreach (Scholarship::where('is_demo', true)->whereNull('club_id')->where('institution', $institution)->get() as $s) {
                $target = self::deadline($days);
                if ($s->deadline !== null && $s->deadline->gte($target)) {
                    $scholarships['unchanged']++;

                    continue;
                }
                $old = $s->deadline?->toDateString();
                $s->deadline = $target;
                $s->save();
                $scholarships['moved']++;
                // Demo accounts' tracker lines still showing the copied deadline follow it.
                $tracked = ScholarshipApplication::where('scholarship_id', $s->id)->whereIn('user_id', self::demoUserIds())
                    ->whereDate('deadline', $old)->get();
                foreach ($tracked as $line) {
                    $line->deadline = $target;
                    $line->save();
                    $scholarships['tracked']++;
                }
            }
        }

        $examples = self::refreshNewsExamples();
        $trialDays = self::refreshTrialDays($notes);
        $webOffers = self::refreshWebOffers($notes);
        $clubScholarships = self::refreshClubScholarships($notes);

        return [
            "Demo offers: {$offers['moved']} moved ({$offers['reopened']} back on the board), {$offers['unchanged']} already fine, {$offers['kept']} left as they are (hidden, removed, reported or refused).",
            "Demo virtual trials: {$trials['moved']} moved, {$trials['unchanged']} already fine, {$trials['kept']} left as they are.",
            "Demo scholarships: {$scholarships['moved']} moved ({$scholarships['tracked']} tracker lines), {$scholarships['unchanged']} already fine.",
            "Example news and scores: {$examples['articles']} articles and {$examples['matches']} matches moved, {$examples['kept']} changed by an admin left as they are.",
            "Example trial days: {$trialDays['moved']} moved, {$trialDays['unchanged']} already fine, {$trialDays['kept']} left as they are (cancelled, hidden, removed or refused).",
            "Example web offers: {$webOffers['moved']} moved, {$webOffers['unchanged']} already fine, {$webOffers['kept']} left as they are (changed, taken off or removed by the team, or refused).",
            "Demo club scholarships: {$clubScholarships['moved']} moved ({$clubScholarships['tracked']} tracker lines), {$clubScholarships['unchanged']} already fine, {$clubScholarships['kept']} left as they are (refused).",
            ...$notes,
        ];
    }

    /**
     * Example articles and matches (is_example) keep their place relative to today: "2 h ago", a live match, tomorrow's
     * match. Rows an admin changed (audit_log edited/updated/hidden) or took off the site are left as they are.
     *
     * @return array{articles: int, matches: int, kept: int}
     */
    private static function refreshNewsExamples(): array
    {
        $count = ['articles' => 0, 'matches' => 0, 'kept' => 0];
        $slack = self::EXAMPLE_SLACK_HOURS;

        foreach (NewsArticle::where('is_example', true)->get() as $article) {
            $hours = self::NEWS[$article->translations['en']['title'] ?? $article->title] ?? null;
            if ($hours === null) {
                continue;
            }
            if ($article->status !== 'published' || self::changedByAdmin($article, ['news_article.edited', 'news_article.hidden'])) {
                $count['kept']++;

                continue;
            }
            $target = now()->subHours($hours);
            if ($article->published_at === null || $article->published_at->lt($target->copy()->subHours($slack))) {
                $article->forceFill(['published_at' => $target])->save();
                $count['articles']++;
            }
        }

        foreach (FootballMatch::where('is_example', true)->get() as $match) {
            $demo = self::MATCHES[$match->home_team.'|'.$match->away_team] ?? null;
            if ($demo === null) {
                continue;
            }
            if (self::changedByAdmin($match, ['football_match.updated'])) {
                $count['kept']++;

                continue;
            }
            $target = self::exampleKickoff($demo[4]);
            if ($match->kickoff_at === null || $match->kickoff_at->lt($target->copy()->subHours($slack))) {
                $match->forceFill(['kickoff_at' => $target])->save();
                $count['matches']++;
            }
        }

        return $count;
    }

    /**
     * Example trial days (is_example, in a demo club) stay in the future: an event behind today + its days moves there
     * (only forward; registrations stay). A cancelled, hidden or removed one is left as it is; a save refused by the
     * publishing rules (e.g. the club lost its verification) is noted.
     *
     * @param  list<string>  $notes
     * @return array{moved: int, unchanged: int, kept: int}
     */
    private static function refreshTrialDays(array &$notes): array
    {
        $count = ['moved' => 0, 'unchanged' => 0, 'kept' => 0];
        foreach (self::TRIAL_DAYS as $title => [$club, $clubCountry, , , $days]) {
            $rows = TrialDay::where('is_example', true)->where('title', $title)->whereIn('club_id', self::demoClubIds($club, $clubCountry))->get();
            foreach ($rows as $day) {
                if ($day->status !== 'published') {
                    $count['kept']++;

                    continue;
                }
                $target = self::deadline($days);
                if ($day->event_date !== null && $day->event_date->gte($target)) {
                    $count['unchanged']++;

                    continue;
                }
                try {
                    $day->event_date = $target;
                    $day->save(); // re-checks the publishing rules
                    $count['moved']++;
                } catch (TrialDayRefused|ValidationException $e) {
                    $count['kept']++;
                    $notes[] = "Trial day #{$day->id} ($title) kept: ".self::reason($e);
                }
            }
        }

        return $count;
    }

    /**
     * The example web offers (WEB_OFFERS: is_example, source web, the demo organisation): the deadline moves ahead, through
     * the model (a published one re-checks the publishing rules). Left as they are once the team edited, took off or removed
     * one (its audit rows), or when it is not on the board.
     *
     * @param  list<string>  $notes
     * @return array{moved: int, unchanged: int, kept: int}
     */
    private static function refreshWebOffers(array &$notes): array
    {
        $count = ['moved' => 0, 'unchanged' => 0, 'kept' => 0];
        foreach (self::WEB_OFFERS as $organisation => [, , , , , , , , , $days]) {
            $rows = Offer::where('source', Offer::SOURCE_WEB)->where('is_example', true)->where('organisation', $organisation)->get();
            foreach ($rows as $offer) {
                if ($offer->status !== 'published' || self::changedByAdmin($offer, ['web_offer.edited', 'web_offer.unpublished', 'web_offer.removed'])) {
                    $count['kept']++;

                    continue;
                }
                $target = self::deadline($days);
                if ($offer->deadline !== null && $offer->deadline->gte($target)) {
                    $count['unchanged']++;

                    continue;
                }
                try {
                    $offer->deadline = $target;
                    $offer->save(); // re-checks the publishing rules
                    $count['moved']++;
                } catch (OfferNotPublishable|ValidationException $e) {
                    $count['kept']++;
                    $notes[] = "Web offer #{$offer->id} ($organisation) kept: ".self::reason($e);
                }
            }
        }

        return $count;
    }

    /**
     * The scholarships demo clubs posted (is_demo, the demo institution, in a demo club): the deadline moves ahead; an open
     * one re-checks the listing rules (a club no longer verified keeps it as it is), a closed one stays closed (only
     * its deadline moves, so the club can reopen it). Demo accounts' tracker lines with the copied deadline follow.
     *
     * @param  list<string>  $notes
     * @return array{moved: int, unchanged: int, kept: int, tracked: int}
     */
    private static function refreshClubScholarships(array &$notes): array
    {
        $count = ['moved' => 0, 'unchanged' => 0, 'kept' => 0, 'tracked' => 0];
        foreach (self::CLUB_SCHOLARSHIPS as $institution => [$club, $clubCountry, $days]) {
            $rows = Scholarship::where('is_demo', true)->where('institution', $institution)
                ->whereIn('club_id', self::demoClubIds($club, $clubCountry))->get();
            foreach ($rows as $s) {
                $target = self::deadline($days);
                if ($s->deadline !== null && $s->deadline->gte($target)) {
                    $count['unchanged']++;

                    continue;
                }
                $old = $s->deadline?->toDateString();
                try {
                    $s->deadline = $target;
                    $s->save(); // an open one re-checks the listing rules
                    $count['moved']++;
                } catch (ScholarshipRefused|ValidationException $e) {
                    $count['kept']++;
                    $notes[] = "Club scholarship #{$s->id} ($institution) kept: ".($e instanceof ScholarshipRefused ? $e->reason : $e->getMessage());

                    continue;
                }
                $tracked = ScholarshipApplication::where('scholarship_id', $s->id)->whereIn('user_id', self::demoUserIds())
                    ->whereDate('deadline', $old)->get();
                foreach ($tracked as $line) {
                    $line->deadline = $target;
                    $line->save();
                    $count['tracked']++;
                }
            }
        }

        return $count;
    }

    /** @param list<string> $actions */
    private static function changedByAdmin(Model $row, array $actions): bool
    {
        return AuditLog::whereIn('action', $actions)->where('target_type', $row->getMorphClass())->where('target_id', $row->getKey())->exists();
    }

    /** @param array{moved: int, reopened: int, unchanged: int, kept: int} $count */
    private static function refreshOffer(Offer $offer, int $days, ?int $newDaysAgo, array &$count, array &$notes): void
    {
        if (in_array($offer->status, ['hidden', 'removed'], true)) {
            $count['kept']++;

            return;
        }
        if ($offer->reports()->whereIn('status', ['open', 'reviewing'])->exists()) {
            $count['kept']++;
            $notes[] = "Offer #{$offer->id} ({$offer->club?->name}) kept: open report.";

            return;
        }

        $target = self::deadline($days);
        if ($offer->deadline === null || $offer->deadline->lt($target)) {
            $offer->deadline = $target;
        }
        // The prototype's two "New" offers stay new (Offer::NEW_DAYS) after a refresh.
        if ($offer->status === 'published' && $newDaysAgo !== null) {
            $publishedAt = today()->subDays($newDaysAgo);
            if ($offer->published_at === null || $offer->published_at->lt($publishedAt)) {
                $offer->published_at = $publishedAt;
            }
        }
        if (! $offer->isDirty()) {
            $count['unchanged']++;

            return;
        }

        $oldDeadline = $offer->getOriginal('deadline');
        $wasOpen = $oldDeadline !== null && Carbon::parse($oldDeadline)->gte(today());
        try {
            $offer->save(); // one by one through the model: a published offer re-checks the publishing rules
        } catch (OfferNotPublishable|ValidationException $e) {
            $count['kept']++;
            $notes[] = "Offer #{$offer->id} ({$offer->club?->name}) kept: ".self::reason($e);

            return;
        }
        $count['moved']++;
        if (! $wasOpen && $offer->fresh()->isOpen()) {
            $count['reopened']++;
        }
    }

    /** @return Collection<int, Offer> */
    private static function demoOffers(string $club, string $country, string $role, string $type, string $position, ?string $creator): Collection
    {
        $query = Offer::with('club')->whereIn('club_id', self::demoClubIds($club, $country))
            ->where('role', $role)->where('type', $type)->where('position', $position);
        if ($creator === null) {
            $query->whereNull('created_by');
        } else {
            $query->where('status', 'draft')->whereIn('created_by', User::where('email', $creator)->select('id'));
        }

        return $query->get();
    }

    /** Clubs with the demo name and country whose members are all demo accounts (a real club never matches). @return list<int> */
    private static function demoClubIds(string $name, string $country): array
    {
        return Club::where('name', $name)->where('country', $country)
            ->whereDoesntHave('members', fn ($q) => $q->whereNotIn('email', self::ACCOUNTS))
            ->pluck('id')->all();
    }

    /** @return list<int> */
    private static function demoUserIds(): array
    {
        return User::whereIn('email', self::ACCOUNTS)->pluck('id')->all();
    }

    private static function reason(\Throwable $e): string
    {
        return $e instanceof OfferNotPublishable || $e instanceof TrialActionRefused || $e instanceof TrialDayRefused ? $e->reason : $e->getMessage();
    }
}
