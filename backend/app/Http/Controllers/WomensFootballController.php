<?php

namespace App\Http\Controllers;

use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\NewsArticle;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Scholarship;
use App\Models\SponsorProfile;
use App\Models\TrialDay;
use App\Models\User;
use App\Services\OfferBoard;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Football › Women's football (football_womansfootball.png; spec: "Offers, players and coaches for the women's game").
 * Public and read only: everything comes from data the other pages already own, nothing is made up (no stats, rankings
 * or AI, Q15):
 * - offers marked women's football by their club (offers.is_womens), through Offer::publiclyVisible();
 * - players: women's football passports in the clubs' talent search (PlayerProfile::inTalentSearch + sex "female",
 *   Q18: under-18s only with a consented guardian). Everyone sees how many; only members of a verified club see who
 *   (name, position, age, country: same as Network › For clubs; never email, phone or date of birth). Contact goes
 *   through the talent search's invitation and Messages (B50), not from here;
 * - coaches who say they coach in women's football (coach_profiles.womens_football), listed on Network › Coaches;
 * - women's football trial days (trial_days.is_womens) through TrialDay::publiclyVisible();
 * - women's football news written by the Contactfoot team (news category "womens").
 * - scholarships marked women's football by their club or the Contactfoot team (scholarships.is_womens, decisions.md
 *   2026-12-29) through Scholarship::publiclyVisible(), soonest deadline first;
 * - sponsor programmes their sponsor marked women's football (sponsor_profiles.is_womens, decisions.md 2026-12-31): only
 *   those Network › Sponsors shows (SponsorProfile::inDirectory: listed, texts approved by the team, account not
 *   suspended), with the approved texts players read there, in the same order (checked first, then by name). The same
 *   for every viewer: the sponsor's own typed texts are only on the Sponsors page. No ids: the rows link nowhere, players
 *   apply on Sponsors.
 */
class WomensFootballController extends Controller
{
    /** Items shown in each list (the counters count them all). */
    public const LIST_LIMIT = 20;

    public const TRIAL_DAYS_LIMIT = 10;

    public const NEWS_LIMIT = 5;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $club = Club::recruitingFor($user);
        $locale = app()->getLocale();

        $offers = Offer::publiclyVisible()->where('is_womens', true);
        $players = PlayerProfile::inTalentSearch()->where('sex', 'female');
        $coaches = CoachProfile::inDirectory()->where('womens_football', true);

        return Inertia::render('womens-football/index', [
            'stats' => OfferBoard::heroStats(),
            'counts' => [
                'offers' => (clone $offers)->count(),
                'players' => (clone $players)->count(),
                'coaches' => (clone $coaches)->count(),
            ],
            'offers' => (clone $offers)->with('club')
                ->orderByRaw('deadline is null')->orderBy('deadline')->orderByDesc('published_at')->orderByDesc('id')
                ->limit(self::LIST_LIMIT)->get()
                ->map(fn (Offer $o) => [
                    'id' => $o->id,
                    'club' => $o->club?->name,
                    'role' => $o->role,
                    'position' => $o->position,
                    'type' => $o->type,
                    'country' => $o->country,
                    'city' => $o->city,
                    'level' => $o->level,
                    'league' => $o->league,
                    'deadline' => $o->deadline?->toDateString(),
                ])->values(),
            // Names only for verified clubs (as the talent search); null = not shown to this viewer.
            'players' => $club === null ? null : (clone $players)->with('user')
                ->orderByDesc('completeness')->orderBy('name')->orderBy('id')
                ->limit(self::LIST_LIMIT)->get()
                // No user id (B118): nothing on this page links to a person; contact goes through the talent search.
                ->map(fn (PlayerProfile $p) => [
                    'name' => $p->name ?: $p->user?->name,
                    'position' => $p->position,
                    'age' => $p->age,
                    'minor' => $p->isMinor(),
                    'country' => $p->origin_country,
                ])->values(),
            'coaches' => (clone $coaches)->with('user')
                ->orderByRaw("case when availability_status = 'available' then 0 else 1 end")->orderBy('name')->orderBy('id')
                ->limit(self::LIST_LIMIT)->get()
                ->map(fn (CoachProfile $c) => [
                    'name' => $c->displayName(),
                    'country' => $c->residence_country ?? $c->origin_country,
                    'licence' => $c->declared_licence,
                    'licence_checked' => $c->licence_checked_at !== null,
                    'licence_not_confirmed' => $c->licence_not_confirmed_at !== null,
                    'speciality' => $c->speciality,
                    'availability_status' => $c->availability_status,
                ])->values(),
            'trialDays' => TrialDay::publiclyVisible()->where('is_womens', true)->with('club')
                ->orderBy('event_date')->orderByRaw('start_time is null')->orderBy('start_time')->orderBy('id')
                ->limit(self::TRIAL_DAYS_LIMIT)->get()
                ->map(fn (TrialDay $d) => [
                    'id' => $d->id,
                    'title' => $d->title,
                    'city' => $d->city,
                    'country' => $d->country,
                    'date' => $d->event_date?->toDateString(),
                    'time' => $d->start_time,
                    'club' => $d->club?->name,
                    'example' => $d->is_example,
                ])->values(),
            'scholarships' => Scholarship::publiclyVisible()->where('is_womens', true)->with('club')
                ->orderBy('deadline')->orderBy('institution')->orderBy('id')->limit(self::LIST_LIMIT)->get()
                ->map(fn (Scholarship $s) => [
                    'id' => $s->id,
                    'institution' => $s->institution,
                    'club' => $s->club?->name,
                    'country' => $s->country,
                    'level' => $s->level,
                    'funding' => $s->funding,
                    'deadline' => $s->deadline->toDateString(),
                    'example' => $s->is_demo,
                ])->values(),
            'sponsors' => SponsorProfile::inDirectory()->where('is_womens', true)->with('approvedText')->get()
                ->sortBy([
                    fn (SponsorProfile $a, SponsorProfile $b) => SponsorsController::checkRank($a) <=> SponsorsController::checkRank($b),
                    fn (SponsorProfile $a, SponsorProfile $b) => strcasecmp((string) $a->approvedText?->name, (string) $b->approvedText?->name),
                ])
                ->take(self::LIST_LIMIT)
                ->map(fn (SponsorProfile $p) => SponsorsController::card($p, $p->approvedText))
                ->values(),
            'news' => NewsArticle::published()->where('category', 'womens')
                ->orderByDesc('published_at')->orderByDesc('id')->limit(self::NEWS_LIMIT)->get()
                ->map(fn (NewsArticle $a) => NewsController::card($a, $locale))->values(),
            'viewer' => $this->viewer($user, $club),
        ]);
    }

    /**
     * Who is looking, for the Players panel: guest (create a player account), recruiter (verified club: sees names),
     * player (whether their own passport is counted here), other.
     *
     * @return array<string, mixed>
     */
    private function viewer(?User $user, ?Club $club): array
    {
        if ($user === null) {
            return ['mode' => 'guest'];
        }
        if ($club !== null) {
            return ['mode' => 'recruiter'];
        }
        if ($user->isPlayer()) {
            $profile = $user->playerProfile()->first();

            return [
                'mode' => 'player',
                'womens' => $profile?->sex === 'female',
                // Counted among the players above (women's football, found by verified clubs).
                'counted' => $profile !== null && PlayerProfile::inTalentSearch()->where('sex', 'female')->whereKey($profile->getKey())->exists(),
            ];
        }

        return ['mode' => 'other'];
    }
}
