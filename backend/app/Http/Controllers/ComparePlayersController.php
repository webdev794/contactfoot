<?php

namespace App\Http\Controllers;

use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\ClubShortlist;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\ContractStatus;
use App\Services\EstimatedValue;
use App\Services\OfferBoard;
use App\Services\ProfilePhoto;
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
 *   strong foot, men's or women's football, contract status (only when the player chose to show it to clubs and the
 *   player's current club confirmed it, ContractStatus; never for under-18s), latest season with matches in My career
 *   (matches, goals, assists), passport completeness, best check level of the career entries ("none" without entries),
 *   has a video.
 *   Never email, phone, the date of birth, user ids or the estimated value (private to the player). No pace / shooting /
 *   … ratings and no radar: those would be AI ratings from video (Q15), the page says they will come later.
 * - Pickers keep their place (B128): ?players=8,,10 leaves picker 2 empty, so a player keeps their picker and colour.
 * - ?player=8 (the Compare button of the For clubs cards, decisions.md 2026-12-29): that player in picker 1, the other
 *   pickers as without a link (shortlist first). A player in the link the club may not compare (not in its talent search,
 *   e.g. an under-18 without a guardian link that counts, a hidden passport, an unknown id) leaves that picker empty with
 *   the notice compare.not_comparable, which never says why.
 */
class ComparePlayersController extends Controller
{
    /** Columns compared at once (prototype): one picker each. */
    public const MAX_SELECTED = 3;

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
                'me' => $profile ? $this->columns(collect([$profile]), $user)[0] : null,
                'myStatus' => [
                    'hasProfile' => $profile !== null,
                    'listed' => $profile !== null && PlayerProfile::inTalentSearch()->whereKey($profile->id)->exists(),
                    'contract' => ContractStatus::forClubs(ContractStatus::of($profile))['state'],
                ],
            ]);
        }
        if ($club === null) {
            return Inertia::render('compare-players/index', $props);
        }

        $shortlisted = ClubShortlist::where('club_id', $club->id)->pluck('player_user_id')->all();
        $pool = $this->pool($shortlisted);
        [$slots, $refused] = $this->selection($request, $pool);
        $selected = collect($slots)->filter()->values();
        // A valid pick outside the first POOL_MAX (still in the talent search) stays offered in its picker.
        $missing = $selected->reject(fn (PlayerProfile $p) => $pool->contains('id', $p->id));
        $pool = $pool->concat($missing);

        return Inertia::render('compare-players/index', [
            ...$props,
            'pool' => $pool->map(fn (PlayerProfile $p) => [
                'key' => $p->id,
                // B138: without invisible / direction-control characters (an <option> can't isolate its text).
                'name' => $p->displayName(),
                'position' => $p->position,
                'shortlisted' => in_array($p->user_id, $shortlisted, true),
            ])->values(),
            // Passport id per picker, null for an empty picker (B128: players keep their picker and colour).
            'selected' => array_map(fn (?PlayerProfile $p) => $p?->id, $slots),
            // The columns, in picker order (empty pickers left out).
            'players' => $this->columns($selected, $user),
            'maxSelected' => self::MAX_SELECTED,
            // A player in the link who can't be compared here (translation key), null otherwise.
            'notice' => $refused ? 'compare.not_comparable' : null,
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
     * ?players=12,,56 (passport ids, one part per picker in picker order; an empty part is an empty picker): only the
     * first MAX_SELECTED parts are read, each kept only when it is a player of the talent search not picked in an earlier
     * picker, else that picker is empty (B128: nobody moves to another picker). Empty pickers at the end are left out.
     * Without the parameter: ?player=12 (Compare button) puts that player in picker 1 and the first other players of the
     * pool (shortlist first) in the next pickers; without either, the first players of the pool.
     * "Refused" is true when a part that is not empty names no player of the talent search (any id, a text, an array):
     * the notice, never an error, and never a reason.
     *
     * @param  Collection<int, PlayerProfile>  $pool
     * @return array{0: list<PlayerProfile|null>, 1: bool} one entry per picker, refused
     */
    private function selection(Request $request, Collection $pool): array
    {
        if (! $request->has('players')) {
            $raw = $request->query('player');
            if ($raw === null) {
                return [$pool->take(self::MAX_SELECTED)->values()->all(), false];
            }
            $id = is_string($raw) ? self::passportId($raw) : null;
            $player = $id === null ? null : PlayerProfile::inTalentSearch()->whereKey($id)->with('user')->first();
            $others = $pool->reject(fn (PlayerProfile $p) => $p->id === $player?->id)->take(self::MAX_SELECTED - 1)->values()->all();

            return [[$player, ...$others], $player === null];
        }
        $raw = $request->query('players');
        $parts = is_string($raw) ? array_map('trim', array_slice(explode(',', $raw), 0, self::MAX_SELECTED)) : [];
        $ids = array_map(fn (string $v) => self::passportId($v), $parts);
        $found = PlayerProfile::inTalentSearch()->whereIn('id', array_filter($ids))->with('user')->get()->keyBy('id');
        // A part that is not empty but names nobody the club may compare (a repeated player is only dropped).
        $refused = ! is_string($raw) && $raw !== null;
        foreach ($parts as $i => $part) {
            $refused = $refused || ($part !== '' && ($ids[$i] === null || ! $found->has($ids[$i])));
        }

        $slots = [];
        foreach ($ids as $id) {
            $taken = in_array($id, array_map(fn (?PlayerProfile $p) => $p?->id, $slots), true);
            $slots[] = $id !== null && ! $taken ? $found->get($id) : null;
        }
        while ($slots !== [] && end($slots) === null) {
            array_pop($slots);
        }

        return [$slots, $refused];
    }

    /** A passport id typed in a link ("12"), null for anything else. */
    private static function passportId(string $value): ?int
    {
        $id = filter_var(trim($value), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }

    /**
     * Latest season / academy year with matches in My career, even when goals and assists were left blank (B125: a
     * goalkeeper or defender often leaves them blank; My estimated value needs them for its goals + assists factor, so
     * EstimatedValue::stats skips such entries, this row must not). Call-ups and awards never.
     */
    private static function latestSeason(PlayerProfile $p): ?CareerEntry
    {
        return $p->careerEntries()->reorder()
            ->whereIn('type', ['season', 'academy'])->where('matches', '>', 0)
            ->orderByDesc('year')->orderByDesc('id')->first();
    }

    /**
     * One column per player: what a verified club may see (also the player's own "compare me" column).
     *
     * @param  Collection<int, PlayerProfile>  $profiles
     * @return list<array<string, mixed>>
     */
    private function columns(Collection $profiles, User $viewer): array
    {
        $userIds = $profiles->pluck('user_id')->all();
        $withVideo = Media::whereIn('user_id', $userIds)->where('kind', 'video')->distinct()->pluck('user_id')->all();
        $contracts = ContractStatus::forProfiles($profiles);
        // Profile photos of every column in a fixed number of queries (ProfilePhoto::urlsFor, same answers as urlFor).
        $photos = ProfilePhoto::urlsFor($userIds, $viewer, ProfilePhoto::SMALL);

        return $profiles->map(function (PlayerProfile $p) use ($withVideo, $contracts, $photos) {
            $season = self::latestSeason($p);
            [$reliability, , $entries] = EstimatedValue::reliability($p);

            return [
                'key' => $p->id,
                'name' => $p->displayName(),
                // Profile photo (decisions.md 2026-12-30): the viewer's short-lived link when ProfilePhoto allows it, else null (initials).
                'photo' => $photos[$p->user_id] ?? null,
                'position' => $p->position,
                'age' => $p->age,
                'minor' => $p->isMinor(),
                'country' => $p->origin_country,
                'height_cm' => $p->height_cm,
                'strong_foot' => $p->strong_foot,
                'sex' => $p->sex,
                // Free agents (decisions.md 2026-12-23): only a status the player's current club confirmed, with that
                // club's name and the day; "unconfirmed" never says why; never for under-18s or without a date of birth.
                'contract' => ContractStatus::forClubs($contracts[$p->id]),
                // Latest season / academy year with matches in My career; goals and assists null when left blank.
                'season' => $season === null ? null : [
                    'matches' => (int) $season->matches,
                    'goals' => $season->goals,
                    'assists' => $season->assists,
                    'year' => (int) $season->year,
                    'end_year' => CareerController::endYear($season),
                    'club' => $season->club_name,
                    // Check level of this entry, shown under the season.
                    'level' => $season->verification_level ?? 'declared',
                ],
                'completeness' => (int) $p->completeness,
                // Best check level of the career entries; "none" without any entry (B135: never "Declared" for nothing).
                'reliability' => $entries === 0 ? 'none' : $reliability,
                'has_video' => in_array($p->user_id, $withVideo, true),
            ];
        })->values()->all();
    }
}
