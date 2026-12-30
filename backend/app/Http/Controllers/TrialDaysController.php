<?php

namespace App\Http\Controllers;

use App\Exceptions\TrialDayRefused;
use App\Models\Club;
use App\Models\Report;
use App\Models\TrialDay;
use App\Models\TrialDayRegistration;
use App\Models\User;
use App\Services\CareerChecks;
use App\Services\Codes;
use App\Services\OfferBoard;
use App\Services\TrialDayAttendance;
use App\Services\TypedText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Football › Trial days (football_trialdays.png): in-person trial events of verified clubs and academies.
 *
 * Everyone sees the open events (TrialDay::publiclyVisible). Players register (User::trialDayBlockReason: date of birth,
 * age range, consented guardian for under-18s, one per event, capacity) and withdraw; they see their own registrations,
 * also when the event was cancelled or hidden pending review ("Registration blocked"). Clubs and academies post events
 * (verified club, free declaration, texts checked by ScamSignals: no fees, no "guaranteed" contract or visa, no outside
 * contact), cancel them and see who registered (name, age, position, country, as for applications); they write through
 * Messages (messages.trial_day). Any signed-in user reports an event; "asks for money" hides it pending review.
 * Errors are translation keys (trial_days.errors.*; scripts/i18n/specs/58-trial-days.json).
 * Attendance (decisions.md 2026-12-30): after the event the organising club marks its registered players present or
 * absent and checks the career entries of the players present (TrialDayAttendance); players and their guardians see it.
 */
class TrialDaysController extends Controller
{
    public const REPORTS_PER_HOUR = 10;

    /** Events on the public list (soonest first). */
    public const LIST_LIMIT = 60;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $mode = match (true) {
            ! $user => 'guest',
            $user->isPlayer() => 'player',
            $user->isClub() => 'club',
            default => 'other',
        };

        $events = TrialDay::publiclyVisible()->with('club')->withCount(['registrations as registered_count' => fn ($q) => $q->where('status', 'registered')])
            ->orderBy('event_date')->orderByRaw('start_time is null')->orderBy('start_time')->orderBy('id')
            ->limit(self::LIST_LIMIT)->get();

        $mine = $mode === 'player'
            ? TrialDayRegistration::where('user_id', $user->id)->get()->keyBy('trial_day_id')
            : collect();
        $myEvents = $mode === 'player' ? $this->myRegisteredEvents($user) : collect();
        $clubEvents = $mode === 'club' ? $this->clubEvents($user) : collect();
        // Part 2: a parent or guardian sees their children's registrations, read only (links that count now).
        $wards = $user ? $user->countingWards()->with('playerProfile')->orderBy('users.id')->get() : collect();

        return Inertia::render('trial-days/index', [
            'stats' => OfferBoard::heroStats(),
            'mode' => $mode,
            'role' => $user?->role,
            'selectedId' => (int) $request->query('event') ?: null,
            'events' => $events->map(fn (TrialDay $d) => $this->eventData($d, $user, $mode, $mine->get($d->id)))->values(),
            'registrations' => $myEvents->map(fn (TrialDay $d) => $this->eventData($d, $user, $mode, $mine->get($d->id)))->values(),
            // Attendance: the player's events that are over (or marked), with what the club marked.
            'pastRegistrations' => $mode === 'player' ? TrialDayAttendance::pastFor($user) : [],
            'clubEvents' => $clubEvents->map(fn (TrialDay $d) => $this->clubEventData($d, $user))->values(),
            'wardRegistrations' => $wards->map(fn (User $ward) => [
                'ward' => ['id' => $ward->id, 'name' => $ward->playerProfile?->name ?: $ward->name],
                'events' => $this->myRegisteredEvents($ward)->map(fn (TrialDay $d) => $this->baseData($d))->values(),
                'past' => TrialDayAttendance::pastFor($ward),
            ])->filter(fn (array $w) => $w['events']->isNotEmpty() || $w['past'] !== [])->values(),
            'clubs' => $mode === 'club' ? $user->clubs()->orderBy('name')->get()
                ->map(fn (Club $c) => ['id' => $c->id, 'name' => $c->name, 'country' => $c->country, 'verified' => $c->isVerified()])->values() : [],
            'options' => [
                'positions' => Codes::positionsFor('player'),
                'countries' => array_map(fn ($c) => ['code' => $c['code'], 'continent' => $c['continent']], Codes::entries('countries')),
                'continents' => Codes::list('continents'),
                'today' => today()->toDateString(),
                'maxDate' => today()->addYear()->toDateString(),
                'maxCapacity' => TrialDay::MAX_CAPACITY,
                'reportTypes' => Codes::list('report_types'),
            ],
        ]);
    }

    // ---- Players ---------------------------------------------------------

    public function register(Request $request, TrialDay $trialDay): RedirectResponse
    {
        $user = $this->player($request);
        try {
            TrialDayRegistration::register($user, $trialDay);
        } catch (TrialDayRefused $e) {
            return back()->withErrors(['register' => 'trial_days.errors.'.$e->reason]);
        }

        return back();
    }

    public function withdraw(Request $request, TrialDay $trialDay): RedirectResponse
    {
        $user = $this->player($request);
        $registration = TrialDayRegistration::where('trial_day_id', $trialDay->id)->where('user_id', $user->id)->first();
        try {
            if (! $registration) {
                throw new TrialDayRefused('not_registered');
            }
            $registration->withdraw();
        } catch (TrialDayRefused $e) {
            return back()->withErrors(['register' => 'trial_days.errors.'.$e->reason]);
        }

        return back();
    }

    // ---- Clubs -----------------------------------------------------------

    public function store(Request $request): RedirectResponse
    {
        $user = $this->clubUser($request);
        $data = $request->validate([
            'club_id' => ['required', 'integer', Rule::in($user->clubs()->pluck('clubs.id')->all())],
            ...$this->eventRules(),
            'position' => ['nullable', 'string', Rule::in(Codes::positionsFor('player'))],
            'age_min' => ['nullable', 'integer', 'between:14,45'],
            'age_max' => ['nullable', 'integer', 'between:14,45', 'gte:age_min'],
            // Football › Women's football: a women's football trial day.
            'is_womens' => ['sometimes', 'boolean'],
            'free_trial_declared' => ['accepted'],
        ], self::MESSAGES);
        if (! Club::find($data['club_id'])?->isVerified()) {
            throw ValidationException::withMessages(['club_id' => 'trial_days.errors.club_not_verified']);
        }
        $data = $this->cleanTexts($data);

        try {
            $day = TrialDay::post($user, [...$data, 'free_trial_declared' => true]);
        } catch (TrialDayRefused $e) {
            return back()->withErrors(['trial_day' => 'trial_days.errors.'.$e->reason]);
        }

        return to_route('trial_days', ['event' => $day->id]);
    }

    /**
     * Part 2 (decisions.md 2026-12-28): a member of the organising club edits its event (TrialDay::EDITABLE: date, time,
     * place, details, places). Only the route's event counts: a club_id, status or other field in the request is ignored,
     * another club's event is refused (403). Cancelled, past, hidden or removed events can't be edited (the reason shows
     * on the form); the texts are cleaned and checked as when posting; the players are told of a new date, time or place.
     */
    public function update(Request $request, TrialDay $trialDay): RedirectResponse
    {
        $user = $this->clubUser($request);
        abort_unless($user->isMemberOf($trialDay->club_id), 403);
        if ($reason = $trialDay->editBlockReason()) {
            return back()->withErrors(['trial_day' => 'trial_days.errors.'.$reason]);
        }
        $data = $this->cleanTexts($request->validate($this->eventRules(), self::MESSAGES));
        try {
            $trialDay->editByClub($user, [...$data, 'venue' => $data['venue'] ?? null, 'start_time' => $data['start_time'] ?? null]);
        } catch (TrialDayRefused $e) {
            return back()->withErrors([$e->reason === 'capacity_below_registered' ? 'capacity' : 'trial_day' => 'trial_days.errors.'.$e->reason]);
        }

        return back();
    }

    /** Validation of the fields a club fills in when posting and editing (TrialDay::EDITABLE). @return array<string, list<mixed>> */
    private function eventRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:'.TrialDay::MAX_TITLE],
            'city' => ['required', 'string', 'max:'.TrialDay::MAX_CITY],
            'country' => ['required', 'string', Codes::rule('countries')],
            'venue' => ['nullable', 'string', 'max:'.TrialDay::MAX_VENUE],
            'event_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:'.today()->addYear()->toDateString()],
            'start_time' => ['nullable', 'date_format:H:i'],
            'capacity' => ['required', 'integer', 'between:'.TrialDay::MIN_CAPACITY.','.TrialDay::MAX_CAPACITY],
            'description' => ['nullable', 'string', 'max:'.TrialDay::MAX_DESCRIPTION],
        ];
    }

    /**
     * The checker on each text, so the error shows under the field that has the problem (the model checks again).
     * B155 (as B154): the one-line texts are saved as the checker reads them (TypedText::clean: no invisible or
     * direction-control characters, one line) and the description without direction controls (line breaks kept), so a
     * sentence typed backwards after a right-to-left override can't pass the checker and read forwards on the page.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function cleanTexts(array $data): array
    {
        $texts = [];
        foreach (['title', 'city', 'venue', 'description'] as $field) {
            // B237: a description with nothing visible left is no description.
            $text = isset($data[$field]) ? ($field === 'description' && TypedText::clean($data[$field]) !== '' ? trim(TypedText::withoutDirectionControls($data[$field])) : TypedText::clean($data[$field])) : '';
            $data[$field] = $text === '' ? null : $text;
            if ($data[$field] === null && in_array($field, ['title', 'city'], true)) {
                $texts[$field] = 'trial_days.errors.required';
            } elseif ($reason = TrialDay::textBlockReason([$data[$field]])) {
                $texts[$field] = 'trial_days.errors.'.$reason;
            }
        }
        if ($texts) {
            throw ValidationException::withMessages($texts);
        }

        return $data;
    }

    /** Error keys of the posting and editing forms. */
    private const MESSAGES = [
        'required' => 'trial_days.errors.required',
        'title.max' => 'trial_days.errors.too_long',
        'city.max' => 'trial_days.errors.too_long',
        'venue.max' => 'trial_days.errors.too_long',
        'description.max' => 'trial_days.errors.too_long',
        'age_max.gte' => 'trial_days.errors.age_range',
        'age_min.between' => 'trial_days.errors.age_range',
        'age_max.between' => 'trial_days.errors.age_range',
        'capacity.between' => 'trial_days.errors.capacity',
        'capacity.integer' => 'trial_days.errors.capacity',
        'after_or_equal' => 'trial_days.errors.date',
        'before_or_equal' => 'trial_days.errors.date',
        'event_date.date_format' => 'trial_days.errors.date',
        'start_time.date_format' => 'trial_days.errors.time',
        'accepted' => 'trial_days.errors.free_trial',
        'is_womens.boolean' => 'trial_days.errors.invalid',
        'string' => 'trial_days.errors.invalid',
        'integer' => 'trial_days.errors.invalid',
        'in' => 'trial_days.errors.invalid',
    ];

    public function cancel(Request $request, TrialDay $trialDay): RedirectResponse
    {
        $user = $this->clubUser($request);
        abort_unless($user->isMemberOf($trialDay->club_id), 403);
        try {
            $trialDay->cancelByClub($user);
        } catch (TrialDayRefused $e) {
            return back()->withErrors(['trial_day' => 'trial_days.errors.'.$e->reason]);
        }

        return back();
    }

    // ---- Attendance (decisions.md 2026-12-30) -----------------------------

    /** A member of the organising club marks a registered player present or absent (from the day after the event). */
    public function attendance(Request $request, TrialDayRegistration $registration): RedirectResponse
    {
        $user = $this->clubUser($request);
        abort_unless($user->isMemberOf((int) $registration->trialDay?->club_id), 403);
        $data = $request->validate(['attendance' => ['required', 'string', Rule::in(TrialDayRegistration::ATTENDANCE)]], ['*' => 'trial_days.errors.invalid']);
        try {
            $registration->markAttendance($user, $data['attendance']);
        } catch (TrialDayRefused $e) {
            return back()->withErrors(['attendance' => 'trial_days.errors.'.$e->reason]);
        } catch (AuthorizationException) {
            abort(403);
        }

        return back();
    }

    /** The club checked one of the career entries of a player marked present, on the version the page showed. */
    public function checkEntry(Request $request, TrialDayRegistration $registration, int $entry): RedirectResponse
    {
        return $this->entryDecision($request, $registration, $entry, true);
    }

    /** The club takes its check back (inside the window). */
    public function uncheckEntry(Request $request, TrialDayRegistration $registration, int $entry): RedirectResponse
    {
        return $this->entryDecision($request, $registration, $entry, false);
    }

    private function entryDecision(Request $request, TrialDayRegistration $registration, int $entry, bool $check): RedirectResponse
    {
        $user = $this->clubUser($request);
        abort_unless($user->isMemberOf((int) $registration->trialDay?->club_id), 403);
        $data = $request->validate(['version' => ['required', 'string', 'max:40']], ['*' => 'trial_days.errors.check_changed']);
        try {
            $check ? TrialDayAttendance::check($user, $registration, $entry, $data['version'])
                : TrialDayAttendance::uncheck($user, $registration, $entry, $data['version']);
        } catch (TrialDayRefused $e) {
            return back()->withErrors(['entry_check' => 'trial_days.errors.'.$e->reason]);
        } catch (AuthorizationException) {
            abort(403);
        }

        return back();
    }

    // ---- Reports ---------------------------------------------------------

    /** Same rules as reporting an offer: one report per person, event and reason; hourly limit; money → hidden. */
    public function report(Request $request, TrialDay $trialDay): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'type' => ['required', Codes::rule('report_types')],
            'anonymous' => ['boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
        ], ['type.*' => 'messages.errors.report_type', 'description.*' => 'messages.errors.report_details']);

        // Events on the list, or one the reporter registered for (still shown to them).
        $registered = TrialDayRegistration::where('trial_day_id', $trialDay->id)->where('user_id', $user->id)->exists();
        if (! $trialDay->isPubliclyVisible() && ! ($registered && $trialDay->status === 'published')) {
            return back()->withErrors(['report' => 'not_available']);
        }

        // Same person, same item, same reason: one OPEN report is enough (no second auto-action). Once the team closed
        // it, a new report is saved and its rules run again (a money report hides the item again, B239).
        $reportKey = ['reporter_id' => $user->id, 'reportable_type' => $trialDay->getMorphClass(), 'reportable_id' => $trialDay->id, 'type' => $data['type']];
        if (Report::unhandled()->where($reportKey)->exists()) {
            return back();
        }

        $key = 'trial-day-report:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::REPORTS_PER_HOUR)) {
            return back()->withErrors(['report' => 'rate_limited']);
        }
        RateLimiter::hit($key, 3600);

        Report::openOnce($reportKey, [
            'is_anonymous' => (bool) ($data['anonymous'] ?? false),
            'description' => $data['description'] ?? null,
        ]);

        return back();
    }

    // ---- Data ------------------------------------------------------------

    /**
     * Upcoming events the player registered for (any status, so a cancelled or hidden one is explained); also a guardian's
     * read-only list of their child's. @return Collection<int, TrialDay>
     */
    private function myRegisteredEvents(User $user): Collection
    {
        return TrialDay::with('club')->withCount(['registrations as registered_count' => fn ($q) => $q->where('status', 'registered')])
            ->whereIn('id', TrialDayRegistration::where('user_id', $user->id)->where('status', 'registered')->select('trial_day_id'))
            ->whereDate('event_date', '>=', today())
            ->orderBy('event_date')->orderBy('id')->get();
    }

    /** The events of the user's clubs: upcoming first (soonest first), then past ones (latest first). @return Collection<int, TrialDay> */
    private function clubEvents(User $user): Collection
    {
        return TrialDay::with(['club', 'registrations' => fn ($q) => $q->where('status', 'registered')->with('user.playerProfile')->orderBy('registered_at')->orderBy('id')])
            ->withCount(['registrations as registered_count' => fn ($q) => $q->where('status', 'registered')])
            ->whereIn('club_id', OfferBoard::memberClubIds($user))
            ->orderByRaw('case when event_date >= ? then 0 else 1 end', [today()->toDateString()])
            ->orderByRaw('case when event_date >= ? then event_date end asc', [today()->toDateString()])
            ->orderByDesc('event_date')->orderByDesc('id')
            ->limit(100)->get();
    }

    private function baseData(TrialDay $d): array
    {
        return [
            'id' => $d->id,
            'title' => $d->title,
            'city' => $d->city,
            'country' => $d->country,
            'venue' => $d->venue,
            'date' => $d->event_date?->toDateString(),
            'time' => $d->start_time,
            'position' => $d->position,
            'age_min' => $d->age_min,
            'age_max' => $d->age_max,
            'capacity' => $d->capacity,
            'spots_left' => max(0, $d->capacity - (int) $d->registered_count),
            'description' => $d->description,
            'club' => ['name' => $d->club?->name, 'country' => $d->club?->country, 'academy' => (bool) $d->club?->isAcademy()],
            'status' => $d->status,
            'open' => $d->isOpen(),
            'example' => $d->is_example,
            'womens' => (bool) $d->is_womens,
        ];
    }

    private function eventData(TrialDay $d, ?User $user, string $mode, ?TrialDayRegistration $registration): array
    {
        $data = $this->baseData($d);
        if ($mode === 'player') {
            $registered = $registration?->status === 'registered';
            $data['registration'] = $registration ? ['id' => $registration->id, 'status' => $registration->status] : null;
            $data['block'] = $registered ? null : $user->trialDayBlockReason($d);
        }

        return $data;
    }

    /** A club's own event with who registered (only while the club is verified, as for virtual trials). */
    private function clubEventData(TrialDay $d, User $user): array
    {
        $verified = (bool) $d->club?->isVerified();
        // Attendance: open from the day after the event for ATTENDANCE_DAYS days (published event, verified club).
        $probe = (new TrialDayRegistration)->forceFill(['status' => 'registered'])->setRelation('trialDay', $d);
        $attendanceReason = $probe->attendanceBlockReason();
        $visible = $verified && $d->registrations->contains(fn (TrialDayRegistration $r) => $r->attendance === TrialDayRegistration::PRESENT)
            ? CareerChecks::visibleProfiles()->whereIn('user_id', $d->registrations->pluck('user_id'))->pluck('user_id')->flip()
            : collect();

        return [
            ...$this->baseData($d),
            'club_verified' => $verified,
            'past' => $d->event_date !== null && $d->event_date->lt(today()),
            // Part 2: the organising club may edit it (published, not past, club verified).
            'editable' => $d->editBlockReason() === null,
            // B117: hidden after an "asks for money" report: no messages to the registered players through it.
            'messaging_blocked' => $d->isHeldForMoneyReport(),
            'attendance_open' => $attendanceReason === null,
            'attendance_reason' => $attendanceReason,
            'attendance_until' => $probe->attendanceUntil(),
            'registered' => $verified ? $d->registrations->map(function (TrialDayRegistration $r) use ($visible) {
                $profile = $r->user?->playerProfile;

                return [
                    ...TrialDayAttendance::forClub($r, $visible->has($r->user_id)),
                    'id' => $r->id,
                    'registered_at' => $r->registered_at?->toDateString(),
                    'player' => [
                        'name' => $profile?->name ?: $r->user?->name,
                        'age' => $r->user?->age(),
                        'position' => $profile?->position,
                        'country' => $profile?->residence_country ?? $profile?->origin_country,
                    ],
                ];
            })->values()->all() : [],
        ];
    }

    // ---- Helpers ---------------------------------------------------------

    private function player(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isPlayer(), 403);
        abort_if($user->isSuspended(), 403);

        return $user;
    }

    private function clubUser(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isClub(), 403);
        abort_if($user->isSuspended(), 403);

        return $user;
    }
}
