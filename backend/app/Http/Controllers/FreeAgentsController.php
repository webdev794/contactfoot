<?php

namespace App\Http\Controllers;

use App\Models\AdminDecision;
use App\Models\Club;
use App\Models\ClubShortlist;
use App\Models\ContractConfirmation;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use App\Services\Codes;
use App\Services\ContractStatus;
use App\Services\OfferBoard;
use App\Services\ProfilePhoto;
use App\Services\TypedText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Data › "Free agents" (data_freeagents.png; Contact opens Messages, freeagents_contact.png): players who are free or
 * near the end of their contract, for staff of verified clubs and academies (decisions.md 2026-12-23).
 *
 * - Who sees players: members of a verified club (Club::recruitingFor), as the talent search. Players listed: in the
 *   talent search (PlayerProfile::inTalentSearch), 18 or older by date of birth (never an under-18, even with a
 *   guardian; never without a date of birth), whose contract status their current club confirmed and is still current
 *   (App\Services\ContractStatus). Cards: name, position, age, country of origin, the confirmed status ("Free agent
 *   now" / "Contract ends in N months") with the confirming club and day, that club's level, video yes / no, the
 *   club's shortlist star. Never email, phone, the date of birth or the estimated value (private to the player).
 *   User ids are sent, as on /clubs cards, for the star (clubs.shortlist) and Contact (messages.contact: the Messages
 *   safety rules, B50), and in the club's Contract confirmations rows (free_agents.decide); only to members of
 *   verified clubs (decisions.md 2026-12-23 "who sees what").
 * - Contract confirmations: the club's staff confirm or reject the status declared by players who name the club on
 *   their latest season in My career (ContractConfirmation::decide, audit_log). The page sends the declaration it
 *   showed, so a decision never applies to a newer one.
 * - Players: only their own status (and their card as clubs see it, once listed), with links to My estimated value.
 * - Everyone else (guests, other roles, unverified or suspended clubs): the explanation, as on /clubs. No player data.
 * The page has its own limiter (a script can't read the list through it quickly); errors are translation keys.
 */
class FreeAgentsController extends Controller
{
    /** Cards sent at most: free agents first, then the contracts ending soonest. */
    public const MAX_LISTED = 300;

    /** Rows of the club's "Contract confirmations" list at most (waiting ones first). */
    public const MAX_CONFIRMATIONS = 100;

    /** The "contracts ending within 6 months" counter (the page's filters: 6 and 12 months, as the design). */
    public const SOON_MONTHS = 6;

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
            'clubName' => $club ? TypedText::clean($club->name) : null,
        ];

        if ($mode === 'self') {
            return Inertia::render('free-agents/index', [...$props, ...$this->ownStatus($user)]);
        }
        if ($club === null) {
            return Inertia::render('free-agents/index', $props);
        }

        $shortlisted = ClubShortlist::where('club_id', $club->id)->pluck('player_user_id')->all();
        $listed = $this->listed();
        $cards = $this->cards($listed->take(self::MAX_LISTED), $shortlisted, $user);
        $confirmations = $this->confirmations($club);

        return Inertia::render('free-agents/index', [
            ...$props,
            'players' => $cards,
            'total' => $listed->count(),
            'counts' => [
                'free' => $listed->where('status.free_agent', true)->count(),
                'soon' => $listed->filter(fn (array $l) => ! $l['status']['free_agent'] && $l['status']['months'] <= self::SOON_MONTHS)->count(),
                'shortlist' => $listed->filter(fn (array $l) => in_array($l['profile']->user_id, $shortlisted, true))->count(),
            ],
            'confirmations' => $confirmations['rows'],
            // Counted before the list is cut at MAX_CONFIRMATIONS (B147): the waiting notice and "The first … are shown".
            'confirmationsWaiting' => $confirmations['waiting'],
            'confirmationsTotal' => $confirmations['total'],
            'options' => [
                'positions' => Codes::positionsFor('player'),
                'regions' => Codes::list('african_regions'),
            ],
        ]);
    }

    /**
     * A member of the verified club confirms or rejects what a player declared (Contract confirmations). Only for a
     * player whose current club is this club, with the very declaration the page showed (declared_on, months);
     * anything else gets the same "changed" answer (no hint about other players), also an account id that doesn't
     * exist (looked up here, not by route binding, so no 404 tells which ids exist: B144).
     */
    public function decide(Request $request, string $player): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $club = Club::recruitingFor($user);
        abort_if($club === null, 403);
        $data = $request->validate([
            'decision' => ['required', 'string', 'in:confirm,reject'],
            'declared_on' => ['required', 'date_format:Y-m-d'],
            'months' => ['required', 'integer', 'between:0,'.ValueSetting::MAX_CONTRACT_MONTHS],
        ], [
            'decision.*' => 'free_agents.errors.invalid',
            'declared_on.*' => 'free_agents.errors.invalid',
            'months.*' => 'free_agents.errors.invalid',
        ]);

        $account = User::find($player);
        $profile = $account?->isPlayer() ? $account->playerProfile()->first() : null;
        $settings = $profile ? ValueSetting::where('user_id', $account->id)->first() : null;
        $status = $profile && PlayerProfile::inTalentSearch()->whereKey($profile->id)->exists() ? ContractStatus::of($profile) : null;
        $decidable = $account !== null && $status !== null && $settings !== null
            && $status['club_id'] === $club->id
            && in_array($status['state'], ['pending', 'confirmed', 'rejected'], true)
            && $settings->contract_months === (int) $data['months']
            && $settings->contract_set_on?->toDateString() === $data['declared_on'];
        if (! $decidable) {
            throw ValidationException::withMessages(['decision' => 'free_agents.errors.changed']);
        }

        ContractConfirmation::decide($club, $account, $settings,
            $data['decision'] === 'confirm' ? ContractConfirmation::CONFIRMED : ContractConfirmation::REJECTED, $user);

        return back();
    }

    /** Adults of the talent search (by date of birth: never an under-18, even with a guardian). */
    private static function adultsInSearch(): Builder
    {
        return PlayerProfile::inTalentSearch()
            ->whereDate('date_of_birth', '<=', today()->subYears(User::ADULT_AGE)->toDateString());
    }

    /**
     * Every listed player with their status: free agents first, then the months left, then the name.
     *
     * @return Collection<int, array{profile: PlayerProfile, status: array<string, mixed>}>
     */
    private function listed(): Collection
    {
        $profiles = self::adultsInSearch()
            ->whereIn('user_id', ContractConfirmation::where('status', ContractConfirmation::CONFIRMED)->select('player_user_id'))
            ->with('user')->get();
        $statuses = ContractStatus::forProfiles($profiles);

        return $profiles
            ->filter(fn (PlayerProfile $p) => $statuses[$p->id]['state'] === 'confirmed')
            ->map(fn (PlayerProfile $p) => ['profile' => $p, 'status' => $statuses[$p->id]])
            ->sort(fn (array $a, array $b) => [$a['status']['free_agent'] ? 0 : 1, $a['status']['months'] ?? 0, $a['profile']->displayName(), $a['profile']->id]
                <=> [$b['status']['free_agent'] ? 0 : 1, $b['status']['months'] ?? 0, $b['profile']->displayName(), $b['profile']->id])
            ->values();
    }

    /**
     * What a verified club sees of a listed player: no email, phone, date of birth (age only) or estimated value.
     *
     * @param  Collection<int, array{profile: PlayerProfile, status: array<string, mixed>}>  $listed
     * @param  list<int>  $shortlisted  user ids on the club's shortlist
     * @return list<array<string, mixed>>
     */
    private function cards(Collection $listed, array $shortlisted, User $viewer): array
    {
        $userIds = $listed->map(fn (array $l) => $l['profile']->user_id)->all();
        $withVideo = Media::whereIn('user_id', $userIds)->where('kind', 'video')->distinct()->pluck('user_id')->all();
        // Profile photos of the whole list in a fixed number of queries (ProfilePhoto::urlsFor, same answers as urlFor).
        $photos = ProfilePhoto::urlsFor($userIds, $viewer, ProfilePhoto::SMALL);
        $regions = [];
        foreach (Codes::entries('african_regions') as $region) {
            foreach ($region['countries'] as $country) {
                $regions[$country] = $region['code'];
            }
        }

        return $listed->map(function (array $l) use ($withVideo, $shortlisted, $regions, $photos) {
            /** @var PlayerProfile $p */
            $p = $l['profile'];

            return [
                'id' => $p->user_id,
                'name' => $p->displayName(),
                // Profile photo (decisions.md 2026-12-30): the viewer's short-lived link when ProfilePhoto allows it, else null (initials).
                'photo' => $photos[$p->user_id] ?? null,
                'position' => $p->position,
                'age' => $p->age,
                'country' => $p->origin_country,
                'region' => $regions[$p->origin_country] ?? null,
                'sex' => $p->sex,
                'has_video' => in_array($p->user_id, $withVideo, true),
                'shortlisted' => in_array($p->user_id, $shortlisted, true),
                // free_agent | months, with the confirming club and day (ContractStatus::forClubs).
                'contract' => ContractStatus::forClubs($l['status']),
                // The confirming club's level (offer_levels), as the design's league tag; never the player's private settings.
                'club_level' => $l['status']['club_level'],
            ];
        })->values()->all();
    }

    /**
     * "Contract confirmations" of the club: players of the talent search (adults) who show their contract status, gave
     * months and name this club on their latest season / academy year. Waiting ones first, then the newest declarations;
     * at most MAX_CONFIRMATIONS rows, with the number waiting and the number of rows before that cut.
     *
     * @return array{rows: list<array<string, mixed>>, waiting: int, total: int}
     */
    private function confirmations(Club $club): array
    {
        $profiles = self::adultsInSearch()
            ->whereIn('user_id', ValueSetting::where('contract_visible_to_clubs', true)->whereNotNull('contract_months')->select('user_id'))
            ->whereHas('careerEntries', fn (Builder $q) => $q->whereIn('type', ContractStatus::CLUB_ENTRY_TYPES))
            ->with('user')->get();
        $statuses = ContractStatus::forProfiles($profiles);
        $settings = ValueSetting::whereIn('user_id', $profiles->pluck('user_id'))->get()->keyBy('user_id');
        $mine = $profiles->filter(fn (PlayerProfile $p) => $statuses[$p->id]['club_id'] === $club->id
            && in_array($statuses[$p->id]['state'], ['pending', 'confirmed', 'rejected'], true));

        $rows = $mine
            ->sort(fn (PlayerProfile $a, PlayerProfile $b) => [$statuses[$a->id]['state'] === 'pending' ? 0 : 1, $statuses[$b->id]['declared_on'], $a->displayName()]
                <=> [$statuses[$b->id]['state'] === 'pending' ? 0 : 1, $statuses[$a->id]['declared_on'], $b->displayName()])
            ->take(self::MAX_CONFIRMATIONS)
            ->map(fn (PlayerProfile $p) => [
                'id' => $p->user_id,
                'name' => $p->displayName(),
                'position' => $p->position,
                'age' => $p->age,
                'state' => $statuses[$p->id]['state'],
                'free_agent' => $statuses[$p->id]['free_agent'],
                'months' => $statuses[$p->id]['months'],
                // The declaration shown, sent back with the decision (never applied to a newer one).
                'declared_months' => $settings->get($p->user_id)?->contract_months,
                'declared_on' => $statuses[$p->id]['declared_on'],
                'decided_on' => $statuses[$p->id]['decided_on'],
            ])->values()->all();

        return [
            'rows' => $rows,
            'waiting' => $mine->filter(fn (PlayerProfile $p) => $statuses[$p->id]['state'] === 'pending')->count(),
            'total' => $mine->count(),
        ];
    }

    /**
     * A player's own status: where their declaration stands (state, club, days) and, once listed, their card as clubs
     * see it. The first reason they are not listed comes first.
     *
     * @return array<string, mixed>
     */
    private function ownStatus(User $user): array
    {
        $profile = $user->playerProfile()->first();
        $status = ContractStatus::of($profile);
        $inSearch = $profile !== null && PlayerProfile::inTalentSearch()->whereKey($profile->id)->exists();
        $state = match (true) {
            $profile === null => 'no_profile',
            $profile->date_of_birth === null => 'no_birth_date',
            $status['state'] === 'minor' => 'minor',
            ! $inSearch => 'not_in_search',
            // Administration part 3b: decided by the Contactfoot team (the club is not on Contactfoot).
            $status['by_team'] => 'team_'.$status['state'],
            default => $status['state'],
        };
        // The reason the team gave the player for a rejection (also in their bell).
        $teamReason = $state === 'team_rejected'
            ? AdminDecision::whereKey(ContractConfirmation::where('player_user_id', $user->id)->value('team_decision_id'))->value('reason')
            : null;

        return [
            'me' => [
                'state' => $state,
                'free_agent' => $status['free_agent'],
                // What the player typed on declared_on (My estimated value), as the club's confirmation list shows it.
                'declared_months' => $status['declared_on'] === null ? null
                    : ValueSetting::where('user_id', $user->id)->value('contract_months'),
                'club' => $status['club'],
                'declared_on' => $status['declared_on'],
                'decided_on' => $status['decided_on'],
                'team_reason' => $teamReason,
            ],
            'card' => in_array($state, ['confirmed', 'team_confirmed'], true) ? $this->cards(collect([['profile' => $profile, 'status' => $status]]), [], $user)[0] : null,
        ];
    }
}
