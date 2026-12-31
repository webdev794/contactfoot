<?php

namespace App\Http\Controllers;

use App\Models\AcademyPlayer;
use App\Models\Club;
use App\Models\ClubShortlist;
use App\Models\Media;
use App\Models\Message;
use App\Models\PlayerProfile;
use App\Models\ScoutingNote;
use App\Models\TrialInvitation;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use App\Services\ProfilePhoto;
use App\Services\TypedText;
use App\Services\Video\VideoStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Network › For clubs (network_forclubs.png, Invite popup forclubsinvite_popup.png): talent search for verified
 * clubs/academies (spec: "Player search by position, region, age, sex and nationality; shortlist; trial invitations;
 * scouting notes; academy tracker").
 *
 * - Only members of a verified club (Club::recruitingFor) see players and use the tools; everyone else sees an
 *   explanation (guests a sign-in), and every action answers 403.
 * - Players: PlayerProfile::inTalentSearch() (their own choice, a date of birth, active player account; under-18s
 *   only with a consented guardian, Q18). The same scope limits the counts, shortlist, notes and invitations. Cards never
 *   carry email, phone or the date of birth: the age is computed from it. Videos only through MediaPolicy, with
 *   short-lived links bound to the viewer.
 * - Shortlist, scouting notes and the academy tracker belong to the club (all its members), never shown to the
 *   player or other clubs. Invitations go through Messages (TrialInvitation::send, Conversation safety rules):
 *   under-18s only with a consented guardian, who gets a copy.
 * Errors are translation keys (clubs.errors.*, messages.errors.*).
 */
class ClubsController extends Controller
{
    /** Most player cards sent per search. */
    public const MAX_RESULTS = 60;

    /** "Max age" slider: from the passport's youngest age to 30, where 30 means "any age". */
    public const AGE_FILTER_MIN = 14;

    public const AGE_FILTER_MAX = 30;

    public function __construct(private VideoStorage $videos) {}

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $club = Club::recruitingFor($user);
        $mode = match (true) {
            $user === null => 'guest',
            $club !== null => 'recruiter',
            $user->isPlayer() => 'player',
            $user->isClub() && ! $user->isSuspended() => 'club_unverified',
            default => 'other',
        };

        $props = [
            'stats' => OfferBoard::heroStats(),
            'mode' => $mode,
            'myListing' => $mode === 'player' ? $this->myListing($user) : null,
            'clubName' => $club?->name,
        ];
        if ($club === null) {
            return Inertia::render('clubs/index', $props);
        }

        $filters = $this->filters($request);

        return Inertia::render('clubs/index', [
            ...$props,
            'filters' => $filters,
            // Closures: a filter change reloads only the search (partial reload), not the tools.
            'search' => fn () => $this->search($club, $user, $filters),
            'notes' => fn () => $this->notes($club),
            'notePlayers' => fn () => $this->notePlayers($club),
            'academy' => fn () => AcademyPlayer::where('club_id', $club->id)->orderBy('category')->orderBy('name')->get()
                ->map(fn (AcademyPlayer $a) => $a->only(['id', 'name', 'category', 'goal', 'progress']))->values(),
            'clubOffers' => fn () => OfferBoard::clubOpenOffers($user, 10),
            'options' => [
                'positions' => Codes::positionsFor('player'),
                'regions' => Codes::list('african_regions'),
                'sexes' => Codes::list('player_sexes'),
                'categories' => AcademyPlayer::CATEGORIES,
                'ageMin' => self::AGE_FILTER_MIN,
                'ageMax' => self::AGE_FILTER_MAX,
                'maxNote' => ScoutingNote::MAX_LENGTH,
                'maxMessage' => Message::MAX_LENGTH,
                'inviteFrom' => today()->addDay()->toDateString(),
                'inviteTo' => today()->addDays(TrialInvitation::MAX_DAYS_AHEAD)->toDateString(),
            ],
        ]);
    }

    // ---- Player: their own choice ----------------------------------------------------------

    /** A player shows or hides their passport in the talent search (also in My passport). */
    public function listing(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isPlayer() && ! $user->isSuspended(), 403);
        $data = $request->validate(['in_talent_search' => ['required', 'boolean']], ['in_talent_search.*' => 'clubs.errors.invalid']);
        $profile = $user->playerProfile()->first();
        if ($profile === null) {
            throw ValidationException::withMessages(['in_talent_search' => 'clubs.errors.no_profile']);
        }
        $profile->in_talent_search = (bool) $data['in_talent_search'];
        $profile->save();

        return to_route('clubs');
    }

    // ---- Recruiter tools (verified clubs only) --------------------------------------------

    public function shortlist(Request $request, User $player): RedirectResponse
    {
        [$club, $user] = $this->recruiter($request);
        $this->searchable($player);
        ClubShortlist::firstOrCreate(['club_id' => $club->id, 'player_user_id' => $player->id], ['added_by' => $user->id]);

        return back();
    }

    public function unshortlist(Request $request, User $player): RedirectResponse
    {
        [$club] = $this->recruiter($request);
        // Also for a player who left the search since: the club cleans its own list.
        ClubShortlist::where('club_id', $club->id)->where('player_user_id', $player->id)->first()?->delete();

        return back();
    }

    public function invite(Request $request, User $player): RedirectResponse
    {
        [$club, $user] = $this->recruiter($request);
        $this->searchable($player);
        $data = $request->validate([
            'trial_date' => ['required', 'date_format:Y-m-d', 'after:today', 'before_or_equal:'.today()->addDays(TrialInvitation::MAX_DAYS_AHEAD)->toDateString()],
            'message' => ['required', 'string', 'max:'.Message::MAX_LENGTH],
        ], [
            'trial_date.required' => 'clubs.errors.date_required',
            'trial_date.*' => 'clubs.errors.date_invalid',
            'message.required' => 'clubs.errors.message_required',
            'message.*' => 'clubs.errors.message_invalid',
        ]);
        $message = trim(preg_replace("/[ \t]+/u", ' ', str_replace("\r\n", "\n", TypedText::withoutDirectionControls($data['message']))));
        if ($message === '') {
            throw ValidationException::withMessages(['message' => 'clubs.errors.message_required']);
        }
        $date = Carbon::parse($data['trial_date']);
        if ($reason = TrialInvitation::blockReason($club, $player, $user, $date)) {
            throw ValidationException::withMessages(['invite' => $reason]);
        }
        TrialInvitation::send($club, $player, $user, $date, $message);

        return back();
    }

    public function storeNote(Request $request): RedirectResponse
    {
        [$club, $user] = $this->recruiter($request);
        $data = $request->validate([
            'player_id' => ['required', 'integer'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'body' => ['required', 'string', 'max:'.ScoutingNote::MAX_LENGTH],
        ], [
            'player_id.*' => 'clubs.errors.player_required',
            'rating.*' => 'clubs.errors.rating_invalid',
            'body.required' => 'clubs.errors.note_required',
            'body.*' => 'clubs.errors.note_invalid',
        ]);
        $player = User::find($data['player_id']);
        // Notes only on players the club may see in the search (or already shortlisted and still searchable).
        if (! $player || ! $this->isSearchable($player)) {
            throw ValidationException::withMessages(['player_id' => 'clubs.errors.player_required']);
        }
        $body = trim($data['body']);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'clubs.errors.note_required']);
        }
        if (ScoutingNote::where('club_id', $club->id)->count() >= ScoutingNote::MAX_PER_CLUB) {
            throw ValidationException::withMessages(['body' => 'clubs.errors.too_many']);
        }
        ScoutingNote::create(['club_id' => $club->id, 'player_user_id' => $player->id, 'author_id' => $user->id, 'rating' => $data['rating'], 'body' => $body]);

        return back();
    }

    public function destroyNote(Request $request, ScoutingNote $note): RedirectResponse
    {
        [$club] = $this->recruiter($request);
        // Another club's note: 404, so note ids are not revealed.
        abort_unless($note->club_id === $club->id, 404);
        $note->delete();

        return back();
    }

    public function storeAcademy(Request $request): RedirectResponse
    {
        [$club, $user] = $this->recruiter($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'category' => ['required', 'string', 'in:'.implode(',', AcademyPlayer::CATEGORIES)],
            'goal' => ['required', 'string', 'max:200'],
        ], [
            'name.required' => 'clubs.errors.name_required',
            'name.*' => 'clubs.errors.name_invalid',
            'category.*' => 'clubs.errors.category_invalid',
            'goal.required' => 'clubs.errors.goal_required',
            'goal.*' => 'clubs.errors.goal_invalid',
        ]);
        if (AcademyPlayer::where('club_id', $club->id)->count() >= AcademyPlayer::MAX_PER_CLUB) {
            throw ValidationException::withMessages(['name' => 'clubs.errors.too_many']);
        }
        AcademyPlayer::create(['club_id' => $club->id, 'added_by' => $user->id, 'name' => trim($data['name']), 'category' => $data['category'], 'goal' => trim($data['goal'])]);

        return back();
    }

    public function updateAcademy(Request $request, AcademyPlayer $academyPlayer): RedirectResponse
    {
        [$club] = $this->recruiter($request);
        abort_unless($academyPlayer->club_id === $club->id, 404);
        $data = $request->validate(['progress' => ['required', 'integer', 'between:0,100']], ['progress.*' => 'clubs.errors.progress_invalid']);
        $academyPlayer->update(['progress' => (int) $data['progress']]);

        return back();
    }

    public function destroyAcademy(Request $request, AcademyPlayer $academyPlayer): RedirectResponse
    {
        [$club] = $this->recruiter($request);
        abort_unless($academyPlayer->club_id === $club->id, 404);
        $academyPlayer->delete();

        return back();
    }

    // ---- Helpers ------------------------------------------------------------------------------

    /** @return array{0: Club, 1: User} the verified club the signed-in member recruits for, else 403 */
    private function recruiter(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();
        $club = Club::recruitingFor($user);
        abort_if($club === null, 403);

        return [$club, $user];
    }

    private function isSearchable(User $player): bool
    {
        return PlayerProfile::inTalentSearch()->where('user_id', $player->id)->exists();
    }

    /** Players outside the search (hidden, no date of birth, suspended, not a player): 404, like a missing id. */
    private function searchable(User $player): void
    {
        abort_unless($this->isSearchable($player), 404);
    }

    /** @return array<string, mixed>|null the player's own talent-search state */
    private function myListing(User $user): ?array
    {
        $profile = $user->playerProfile()->first();

        return [
            'hasProfile' => $profile !== null,
            'inSearch' => (bool) $profile?->in_talent_search,
            'hasBirthDate' => $profile?->date_of_birth !== null,
            // Q18: an under-18 is found only once a guardian has given consent.
            'minor' => (bool) $profile?->isMinor(),
            'hasGuardian' => $user->hasLinkedGuardian(),
            'suspended' => $user->isSuspended(),
            'shown' => $profile !== null && PlayerProfile::inTalentSearch()->whereKey($profile->id)->exists(),
            // Hidden by the Contactfoot team after a report (decisions.md 2026-12-31), with the reason it gave.
            'teamHidden' => $profile?->teamHidden(),
        ];
    }

    /** Query filters, unknown values ignored. @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $pick = fn (string $key, array $allowed) => in_array($request->query($key), $allowed, true) ? $request->query($key) : null;
        $age = filter_var($request->query('max_age'), FILTER_VALIDATE_INT);

        return [
            'position' => $pick('position', Codes::positionsFor('player')),
            'region' => $pick('region', Codes::list('african_regions')),
            'country' => $pick('country', Codes::list('countries')),
            'sex' => $pick('sex', Codes::list('player_sexes')),
            'video' => $request->boolean('video'),
            'dual' => $request->boolean('dual'),
            'shortlist' => $request->boolean('shortlist'),
            'max_age' => $age !== false && $age >= self::AGE_FILTER_MIN && $age < self::AGE_FILTER_MAX ? $age : null,
        ];
    }

    /** @return list<string> */
    private static function regionCountries(string $region): array
    {
        $entry = collect(Codes::entries('african_regions'))->firstWhere('code', $region);

        return $entry['countries'] ?? [];
    }

    /** @return array<string, mixed> the cards, totals and filter counts */
    private function search(Club $club, User $viewer, array $f): array
    {
        $shortlisted = ClubShortlist::where('club_id', $club->id)->pluck('player_user_id')->all();
        $base = PlayerProfile::inTalentSearch();

        // Counts for the region and country lists (country of origin), over every player in the search.
        $origins = (clone $base)->whereNotNull('origin_country')->pluck('origin_country');
        $regionCounts = [];
        foreach (Codes::list('african_regions') as $region) {
            $regionCounts[$region] = $origins->intersect(self::regionCountries($region))->count();
        }
        $countryOrigins = $f['region'] ? $origins->intersect(self::regionCountries($f['region'])) : $origins;

        $query = (clone $base)
            ->when($f['position'], fn (Builder $q, $v) => $q->where('position', $v))
            ->when($f['region'], fn (Builder $q, $v) => $q->whereIn('origin_country', self::regionCountries($v)))
            ->when($f['country'], fn (Builder $q, $v) => $q->where('origin_country', $v))
            ->when($f['sex'], fn (Builder $q, $v) => $q->where('sex', $v))
            ->when($f['dual'], fn (Builder $q) => $q->whereNotNull('second_nationality'))
            ->when($f['video'], fn (Builder $q) => $q->whereIn('user_id', Media::where('kind', 'video')->select('user_id')))
            ->when($f['shortlist'], fn (Builder $q) => $q->whereIn('user_id', $shortlisted))
            // Age from the date of birth: "at most N" = born less than N+1 years ago.
            ->when($f['max_age'], fn (Builder $q, $v) => $q->whereDate('date_of_birth', '>', today()->subYears($v + 1)->toDateString()));

        $total = (clone $query)->count();
        $profiles = $query->with('user')->orderByDesc('completeness')->orderBy('name')->orderBy('id')
            ->limit(self::MAX_RESULTS)->get();

        return [
            'players' => $this->cards($profiles, $club, $viewer, $shortlisted),
            'total' => $total,
            // Shortlisted players still in the search (a player who hid their passport is not counted or shown).
            'shortlistCount' => (clone $base)->whereIn('user_id', $shortlisted)->count(),
            'regionCounts' => $regionCounts,
            'countryCounts' => $countryOrigins->countBy()->all(),
        ];
    }

    /**
     * What a verified club sees of a player: no email, phone or date of birth (age only), latest video only when
     * MediaPolicy allows it (short-lived link bound to the viewer).
     *
     * @param  Collection<int, PlayerProfile>  $profiles
     * @param  list<int>  $shortlisted
     * @return list<array<string, mixed>>
     */
    private function cards(Collection $profiles, Club $club, User $viewer, array $shortlisted): array
    {
        $ids = $profiles->pluck('user_id')->all();
        $videos = Media::whereIn('user_id', $ids)->where('kind', 'video')->with('user.playerProfile')
            ->orderByDesc('id')->get()->groupBy('user_id');
        // Profile photos of the whole list in a fixed number of queries (ProfilePhoto::urlsFor, same answers as urlFor).
        $photos = ProfilePhoto::urlsFor($ids, $viewer, ProfilePhoto::SMALL);
        $invited = TrialInvitation::where('club_id', $club->id)->whereIn('player_user_id', $ids)
            ->orderByDesc('id')->get()->groupBy('player_user_id');

        return $profiles->map(function (PlayerProfile $p) use ($videos, $invited, $club, $viewer, $shortlisted, $photos) {
            $player = $p->user;
            $player->setRelation('playerProfile', $p);
            $video = $videos->get($p->user_id)?->first(fn (Media $m) => Gate::forUser($viewer)->allows('view', $m));
            // B75: the invitation sent last (same rule as the Messages header), not the furthest date.
            $lastInvite = $invited->get($p->user_id)?->first();

            return [
                'id' => $p->user_id,
                // Passport id for the Compare button (Compare players picks passports, decisions.md 2026-12-29).
                'profile' => $p->id,
                'name' => $p->name ?: $player->name,
                // Profile photo (decisions.md 2026-12-30): the viewer's short-lived link when ProfilePhoto allows it, else null (initials).
                'photo' => $photos[$p->user_id] ?? null,
                'position' => $p->position,
                'age' => $p->age,
                'minor' => $p->isMinor(),
                'country' => $p->origin_country,
                'second_nationality' => $p->second_nationality,
                'sex' => $p->sex,
                'strong_foot' => $p->strong_foot,
                'height_cm' => $p->height_cm,
                'current_club' => $p->current_club,
                'completeness' => (int) $p->completeness,
                'has_video' => $videos->has($p->user_id),
                // The data saver player's playback (url, low_url, size: VideoStorage::playback, decisions.md 2026-12-30).
                'video' => $video ? ['title' => $video->title, ...$this->videos->playback($video, $viewer)] : null,
                'shortlisted' => in_array($p->user_id, $shortlisted, true),
                'invited_for' => $lastInvite?->trial_date?->toDateString(),
                // Why the club can't invite this player now (translation key), null when it can.
                'inviteBlock' => TrialInvitation::blockReason($club, $player, $viewer),
            ];
        })->values()->all();
    }

    /**
     * The club's notes, newest first. Notes about a player who is no longer in the search (hid their passport, or an
     * under-18 whose guardian consent is missing, Q18) are kept for the club but show no name, only "no longer in
     * the talent search" (available false); they come back when the player is listed again.
     */
    private function notes(Club $club): array
    {
        $notes = ScoutingNote::where('club_id', $club->id)->with(['player.playerProfile', 'author'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get();
        $listed = PlayerProfile::inTalentSearch()->whereIn('user_id', $notes->pluck('player_user_id')->filter()->unique())
            ->pluck('user_id')->all();

        return $notes
            ->map(fn (ScoutingNote $n) => [
                'id' => $n->id,
                'available' => in_array($n->player_user_id, $listed, true),
                'player' => in_array($n->player_user_id, $listed, true) ? ($n->player?->playerProfile?->name ?: $n->player?->name) : null,
                'rating' => $n->rating,
                'body' => $n->body,
                'author' => $n->author?->name,
                'at' => $n->created_at?->toIso8601String(),
            ])->values()->all();
    }

    /** Shortlisted players still in the search: offered first in the note form (the page adds the search results). */
    private function notePlayers(Club $club): array
    {
        $shortlisted = ClubShortlist::where('club_id', $club->id)->pluck('player_user_id');

        return PlayerProfile::inTalentSearch()->whereIn('user_id', $shortlisted)->orderBy('name')->get(['user_id', 'name'])
            ->map(fn (PlayerProfile $p) => ['id' => $p->user_id, 'name' => $p->name, 'shortlisted' => true])
            ->values()->all();
    }
}
