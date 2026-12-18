<?php

namespace App\Services;

use App\Exceptions\OfferNotPublishable;
use App\Exceptions\TrialActionRefused;
use App\Models\Club;
use App\Models\Offer;
use App\Models\Scholarship;
use App\Models\ScholarshipApplication;
use App\Models\User;
use App\Models\VirtualTrial;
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
 * - scholarships: is_demo, no club; demo accounts' tracker rows that still carry the copied deadline.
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

        return [
            "Demo offers: {$offers['moved']} moved ({$offers['reopened']} back on the board), {$offers['unchanged']} already fine, {$offers['kept']} left as they are (hidden, removed, reported or refused).",
            "Demo virtual trials: {$trials['moved']} moved, {$trials['unchanged']} already fine, {$trials['kept']} left as they are.",
            "Demo scholarships: {$scholarships['moved']} moved ({$scholarships['tracked']} tracker lines), {$scholarships['unchanged']} already fine.",
            ...$notes,
        ];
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
        return $e instanceof OfferNotPublishable || $e instanceof TrialActionRefused ? $e->reason : $e->getMessage();
    }
}
