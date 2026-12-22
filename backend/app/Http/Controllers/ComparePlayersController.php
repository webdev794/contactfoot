<?php

namespace App\Http\Controllers;

use App\Models\Club;
use App\Models\ClubShortlist;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use App\Services\EstimatedValue;
use App\Services\OfferBoard;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Data › "Compare players" (data_compareplayers.png): up to three players side by side, for staff of verified clubs and
 * academies (decisions.md, 2026-12-22).
 *
 * - Who: members of a verified club (Club::recruitingFor), as Network › For clubs. The players they can pick are exactly
 *   the ones in their talent search (PlayerProfile::inTalentSearch: their own choice, a date of birth, an active player
 *   account; under-18s only with a consented guardian, Q18), the club's shortlist first. A selection is a list of
 *   passport ids (player_profiles.id, never user ids), each checked against that set: anything else is dropped.
 * - Players: only a "compare me" view of their own column (what clubs see). A player never sees or picks another player.
 * - Everyone else (guests, other roles, unverified or suspended clubs): the explanation, as on /clubs. No player data.
 * - Rows: real data only. Position, age (from the date of birth, never the date itself), country of origin, height,
 *   strong foot, men's or women's football, contract months left (only when the player chose to show them to clubs,
 *   ValueSetting::contractForClubs; never for under-18s), latest season with matches in My career (matches, goals,
 *   assists), passport completeness, best check level of the career entries, has a video. Never email, phone, the date
 *   of birth, user ids or the estimated value (private to the player). No pace / shooting / … ratings and no radar:
 *   those would be AI ratings from video (Q15), the page says they will come later.
 */
class ComparePlayersController extends Controller
{
    /** Columns compared at once (prototype). */
    public const MAX_SELECTED = 3;

    /** Ids read from ?players= (the first valid MAX_SELECTED of them are kept). */
    public const MAX_IDS_READ = 10;

    /** Players offered in the pickers (shortlist first, then the talent search by passport completeness). */
    public const POOL_MAX = 100;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $club = Club::recruitingFor($user);
        $mode = match (true) {
            $user === null => 'guest',
            $club !== null => 'recruiter',
            $user->isPlayer() && ! $user->isSuspended() => 'self',
            $user->isClub() && ! $user->isSuspended() => 'club_unverified',
            default => 'other',
        };

        $props = [
            'stats' => OfferBoard::heroStats(),
            'mode' => $mode,
            'clubName' => $club?->name,
        ];

        if ($mode === 'self') {
            $profile = $user->playerProfile()->first();

            return Inertia::render('compare-players/index', [
                ...$props,
                'me' => $profile ? $this->columns(collect([$profile]))[0] : null,
                'myStatus' => [
                    'hasProfile' => $profile !== null,
                    'listed' => $profile !== null && PlayerProfile::inTalentSearch()->whereKey($profile->id)->exists(),
                    'contract' => ValueSetting::contractForClubs(ValueSetting::where('user_id', $user->id)->first(), $profile)['state'],
                ],
            ]);
        }
        if ($club === null) {
            return Inertia::render('compare-players/index', $props);
        }

        $shortlisted = ClubShortlist::where('club_id', $club->id)->pluck('player_user_id')->all();
        $pool = $this->pool($shortlisted);
        $selected = $this->selection($request, $pool);
        // A valid pick outside the first POOL_MAX (still in the talent search) stays offered in its picker.
        $missing = $selected->reject(fn (PlayerProfile $p) => $pool->contains('id', $p->id));
        $pool = $pool->concat($missing);

        return Inertia::render('compare-players/index', [
            ...$props,
            'pool' => $pool->map(fn (PlayerProfile $p) => [
                'key' => $p->id,
                'name' => $p->name ?: $p->user?->name,
                'position' => $p->position,
                'shortlisted' => in_array($p->user_id, $shortlisted, true),
            ])->values(),
            'selected' => $selected->pluck('id')->values(),
            'players' => $this->columns($selected),
            'maxSelected' => self::MAX_SELECTED,
        ]);
    }

    /**
     * The players the club may pick: in the talent search, shortlisted ones first (by name), then the others by
     * passport completeness (as /clubs), at most POOL_MAX.
     *
     * @param  list<int>  $shortlisted  user ids on the club's shortlist
     * @return Collection<int, PlayerProfile>
     */
    private function pool(array $shortlisted): Collection
    {
        $first = PlayerProfile::inTalentSearch()->whereIn('user_id', $shortlisted)->with('user')
            ->orderBy('name')->orderBy('id')->limit(self::POOL_MAX)->get();
        $rest = PlayerProfile::inTalentSearch()->whereNotIn('user_id', $shortlisted)->with('user')
            ->orderByDesc('completeness')->orderBy('name')->orderBy('id')->limit(self::POOL_MAX - $first->count())->get();

        return $first->concat($rest)->values();
    }

    /**
     * ?players=12,34,56 (passport ids, in column order): only ids in the talent search are kept, without repeats, the first
     * MAX_SELECTED of them (out of the first MAX_IDS_READ ids given). Without the parameter: the first players of the pool (shortlist first).
     *
     * @param  Collection<int, PlayerProfile>  $pool
     * @return Collection<int, PlayerProfile>
     */
    private function selection(Request $request, Collection $pool): Collection
    {
        if (! $request->has('players')) {
            return $pool->take(self::MAX_SELECTED)->values();
        }
        $raw = $request->query('players');
        $ids = collect(is_string($raw) ? explode(',', $raw) : [])
            ->map(fn ($v) => filter_var(trim((string) $v), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))
            ->filter()->unique()->take(self::MAX_IDS_READ)->values();
        if ($ids->isEmpty()) {
            return collect();
        }
        $found = PlayerProfile::inTalentSearch()->whereIn('id', $ids)->with('user')->get()->keyBy('id');

        return $ids->map(fn (int $id) => $found->get($id))->filter()->take(self::MAX_SELECTED)->values();
    }

    /**
     * One column per player: what a verified club may see (also the player's own "compare me" column).
     *
     * @param  Collection<int, PlayerProfile>  $profiles
     * @return list<array<string, mixed>>
     */
    private function columns(Collection $profiles): array
    {
        $userIds = $profiles->pluck('user_id')->all();
        $withVideo = Media::whereIn('user_id', $userIds)->where('kind', 'video')->distinct()->pluck('user_id')->all();
        $settings = ValueSetting::whereIn('user_id', $userIds)->get()->keyBy('user_id');

        return $profiles->map(function (PlayerProfile $p) use ($withVideo, $settings) {
            $stats = EstimatedValue::stats($p);
            [$reliability] = EstimatedValue::reliability($p);

            return [
                'key' => $p->id,
                'name' => $p->name ?: $p->user?->name,
                'position' => $p->position,
                'age' => $p->age,
                'minor' => $p->isMinor(),
                'country' => $p->origin_country,
                'height_cm' => $p->height_cm,
                'strong_foot' => $p->strong_foot,
                'sex' => $p->sex,
                'contract' => ValueSetting::contractForClubs($settings->get($p->user_id), $p),
                // Latest season / academy year with matches in My career (the same one My estimated value uses).
                'season' => $stats === null ? null : [
                    'matches' => $stats['matches'],
                    'goals' => $stats['goals'],
                    'assists' => $stats['assists'],
                    'year' => $stats['year'],
                    'end_year' => $stats['end_year'],
                    'club' => $stats['club'],
                    'level' => $stats['level'],
                ],
                'completeness' => (int) $p->completeness,
                'reliability' => $reliability,
                'has_video' => in_array($p->user_id, $withVideo, true),
            ];
        })->values()->all();
    }
}
