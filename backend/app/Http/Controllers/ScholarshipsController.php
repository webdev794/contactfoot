<?php

namespace App\Http\Controllers;

use App\Exceptions\ScholarshipRefused;
use App\Models\Club;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Report;
use App\Models\Scholarship;
use App\Models\ScholarshipApplication;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My space › Scholarships (myspace_scholarship.png): five steps to a sports scholarship in the USA/Canada,
 * the open scholarships (Scholarship::publiclyVisible; the prototype's demo universities, marked as such, and the
 * scholarships verified clubs and academies post, with the club's name) and the player's own tracker "My
 * applications" (track a listed scholarship or add one by hand, then set its status; "Deadline in N days" near the
 * deadline, "Closed by the club" / "Deadline passed" when it left the list). Public page (decisions Q13): guests read
 * it and are asked to sign in when they act. The tracker is private: nothing is sent to the universities, and a club
 * only sees how many players track its scholarship, never who. Same rules as applying (User::scholarshipBlockReason).
 *
 * Clubs and academies (decisions.md 2026-12-23): "Our scholarships" lists their clubs' scholarships; a member of a
 * verified club posts, edits, closes and reopens them (Scholarship::post / editByClub / closeByClub / reopenByClub,
 * audit_log). Errors are translation keys (scholarships.errors.*; specs/45-scholarships.json, 80-scholarships-clubs.json).
 *
 * Report (decisions.md 2026-12-29; spec 69h-scholarship-reports.json): anyone signed in reports a listed scholarship, as
 * an offer or a trial day (reason, details, anonymous; one open report per member and scholarship; 10 an hour); an
 * "asks for money" report hides a club's scholarship pending review (Report::created). The team decides on Administration
 * › Reports; a hidden or removed scholarship leaves the list and its trackers see "No longer available".
 */
class ScholarshipsController extends Controller
{
    public const REPORTS_PER_HOUR = 10;

    public const MAX_INSTITUTION = 120;

    public const MAX_LEVEL = 40;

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

        $tracked = $mode === 'player'
            ? $user->scholarshipApplications()->with('scholarship.club')->get()
            : collect();
        $trackedIds = $tracked->pluck('scholarship_id')->filter()->all();

        $scholarships = Scholarship::publiclyVisible()->with('club')->orderBy('deadline')->orderBy('institution')->get();
        // The listed scholarships this member already reported and the team has not closed yet (one open report each).
        $reportedIds = $user ? Report::unhandled()->where('reporter_id', $user->id)
            ->where('reportable_type', (new Scholarship)->getMorphClass())->whereIn('reportable_id', $scholarships->pluck('id'))
            ->pluck('reportable_id')->map(fn ($id) => (int) $id)->all() : [];
        // "Message the club" (decisions.md 2026-12-29): guests (sign-in dialog), players and coaches, on a club's rows; the
        // conversation this member already has about each one (the button then reopens it).
        $canMessage = ! $user || $user->isPlayer() || $user->isCoach();
        $conversations = $user && $canMessage ? Conversation::where('context_type', (new Scholarship)->getMorphClass())
            ->whereIn('context_id', $scholarships->pluck('id'))
            ->whereHas('participants', fn ($q) => $q->where('user_id', $user->id)->where('role', ConversationParticipant::PERSON))
            ->pluck('id', 'context_id')->mapWithKeys(fn ($id, $sid) => [(int) $sid => (int) $id])->all() : [];

        $canMark = (bool) $user?->isActiveAdmin();

        return Inertia::render('scholarships/index', [
            'stats' => OfferBoard::heroStats(),
            'mode' => $mode,
            // ?womens=1 (link from Football › Women's football): the list opens on the women's football filter.
            'womensOnly' => $request->boolean('womens'),
            'scholarships' => $scholarships->map(fn (Scholarship $s) => [
                'id' => $s->id,
                'institution' => $s->institution,
                'initials' => $this->initials($s->institution),
                'club' => $s->club?->name,
                'country' => $s->country,
                'level' => $s->level,
                'funding' => $s->funding,
                'deadline' => $s->deadline->toDateString(),
                'age_min' => $s->age_min,
                'age_max' => $s->age_max,
                'is_demo' => $s->is_demo,
                // Marked women's football by its club or the Contactfoot team (tag, filter, Women's football page).
                'is_womens' => $s->is_womens,
                // The Contactfoot team marks its own rows (active admins; a club marks its own in its form).
                'can_mark' => $canMark && $s->club_id === null,
                // A club's own texts (null for the scholarships Contactfoot lists).
                'about' => $s->description,
                'how_to_apply' => $s->how_to_apply,
                'tracked' => in_array($s->id, $trackedIds, true),
                'reported' => in_array($s->id, $reportedIds, true),
                // Message the club that posted it (never on the rows Contactfoot lists, never to its own members).
                'message' => $s->club_id !== null && $canMessage && ! ($user && $s->club && $user->isMemberOf($s->club)),
                'conversation' => $conversations[$s->id] ?? null,
                // Why "Track" is refused for this player (shown when clicked), null when allowed.
                'block' => $mode === 'player' && ! in_array($s->id, $trackedIds, true) ? $user->scholarshipBlockReason($s) : null,
            ])->values(),
            'demo' => $scholarships->contains('is_demo', true),
            'applications' => $tracked->map(fn (ScholarshipApplication $a) => $this->applicationData($a))
                ->sortBy([['deadline', 'asc'], ['id', 'asc']])->values(),
            // Why adding a scholarship by hand is refused (players only), null when allowed.
            'block' => $mode === 'player' ? $user->scholarshipBlockReason() : null,
            // Clubs and academies: "Our scholarships".
            'club' => $mode === 'club' ? $this->clubPanel($user) : null,
            'options' => [
                'statuses' => Codes::list('scholarship_statuses'),
                'reportTypes' => Codes::list('report_types'),
                'today' => today()->toDateString(),
                'maxInstitution' => self::MAX_INSTITUTION,
                'maxLevel' => self::MAX_LEVEL,
                'remindDays' => Scholarship::REMIND_DAYS,
                // The club form.
                'levels' => array_map(fn (string $l) => ['code' => $l, 'country' => Scholarship::LEVEL_COUNTRIES[$l] ?? null], Codes::list('scholarship_levels')),
                'funding' => Codes::list('scholarship_funding'),
                'maxDeadline' => today()->addYear()->toDateString(),
                'minAge' => Scholarship::MIN_AGE,
                'maxAge' => Scholarship::MAX_AGE,
                'maxDescription' => Scholarship::MAX_DESCRIPTION,
                'maxHowToApply' => Scholarship::MAX_HOW_TO_APPLY,
            ],
        ]);
    }

    /** "Track": adds a listed scholarship to the player's tracker (status "to prepare"). */
    public function track(Request $request, Scholarship $scholarship): RedirectResponse
    {
        $user = $request->user();
        if ($reason = $user->scholarshipBlockReason($scholarship)) {
            return back()->withErrors(['scholarship' => 'scholarships.errors.'.$reason]);
        }
        $user->scholarshipApplications()->create([
            'scholarship_id' => $scholarship->id,
            'institution' => $scholarship->institution,
            'level' => $scholarship->level,
            'deadline' => $scholarship->deadline->toDateString(),
        ]);

        return back();
    }

    /** "Add an application": a university the player types in (name, optional level, deadline). */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($reason = $user->scholarshipBlockReason()) {
            return back()->withErrors(['scholarship' => 'scholarships.errors.'.$reason]);
        }
        $data = $request->validate([
            'institution' => ['required', 'string', 'max:'.self::MAX_INSTITUTION],
            'level' => ['nullable', 'string', 'max:'.self::MAX_LEVEL],
            'deadline' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:'.today()->addYears(5)->toDateString()],
        ], [
            'institution.required' => 'scholarships.errors.institution_required',
            'institution.*' => 'scholarships.errors.institution_invalid',
            'level.*' => 'scholarships.errors.level_invalid',
            'deadline.required' => 'scholarships.errors.deadline_required',
            'deadline.*' => 'scholarships.errors.deadline_invalid',
        ]);
        $institution = trim(preg_replace('/\s+/u', ' ', $data['institution']));
        if ($institution === '') {
            return back()->withErrors(['institution' => 'scholarships.errors.institution_required']);
        }
        $level = trim(preg_replace('/\s+/u', ' ', (string) ($data['level'] ?? '')));
        $user->scholarshipApplications()->create([
            'institution' => $institution,
            'level' => $level === '' ? null : $level,
            'deadline' => $data['deadline'],
        ]);

        return back();
    }

    /** The player changes the status of one of his own lines. */
    public function update(Request $request, ScholarshipApplication $application): RedirectResponse
    {
        $this->own($request, $application);
        $data = $request->validate(
            ['status' => ['required', 'string', Codes::rule('scholarship_statuses')]],
            ['status.*' => 'scholarships.errors.status_invalid'],
        );
        $application->update(['status' => $data['status']]);

        return back();
    }

    public function destroy(Request $request, ScholarshipApplication $application): RedirectResponse
    {
        $this->own($request, $application);
        $application->delete();

        return back();
    }

    // ---- Report ------------------------------------------------------------

    /**
     * Report a listed scholarship (same form and rules as reporting an offer or a trial day): a reason from the list,
     * optional details (cleaned by the Report model), anonymous or not. One open report per member and scholarship: sent
     * again while the team has not closed the first, nothing is saved (scholarships.report.already); once closed, a new
     * report is saved and its rules run again. 10 an hour per account. "Asks for money" hides a club's scholarship.
     */
    public function report(Request $request, Scholarship $scholarship): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'type' => ['required', Codes::rule('report_types')],
            'anonymous' => ['boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
        ], ['type.*' => 'messages.errors.report_type', 'description.*' => 'messages.errors.report_details']);

        if (! $scholarship->isOpen()) {
            return back()->withErrors(['report' => 'scholarships.report.not_available']);
        }
        $key = ['reporter_id' => $user->id, 'reportable_type' => $scholarship->getMorphClass(), 'reportable_id' => $scholarship->id];
        if (Report::unhandled()->where($key)->exists()) {
            return back()->withErrors(['report' => 'scholarships.report.already']);
        }
        $limit = 'scholarship-report:'.$user->id;
        if (RateLimiter::tooManyAttempts($limit, self::REPORTS_PER_HOUR)) {
            return back()->withErrors(['report' => 'opportunities.report.rate_limited']);
        }
        RateLimiter::hit($limit, 3600);

        Report::openOnce($key, [
            'type' => $data['type'],
            'is_anonymous' => (bool) ($data['anonymous'] ?? false),
            'description' => $data['description'] ?? null,
        ]);

        return back();
    }

    // ---- Clubs and academies: "Our scholarships" -----------------------------

    /** A member of a verified club or academy posts a scholarship for one of its clubs. */
    public function postScholarship(Request $request): RedirectResponse
    {
        $user = $this->clubUser($request);
        if ($user->isSuspended()) {
            return back()->withErrors(['scholarship' => 'scholarships.errors.suspended']);
        }
        $data = $this->validatedClubFields($request, $user, true);

        return $this->refusable(fn () => Scholarship::post($user, $data));
    }

    public function editScholarship(Request $request, Scholarship $scholarship): RedirectResponse
    {
        $user = $this->clubUser($request);
        $this->member($user, $scholarship);
        if ($user->isSuspended()) {
            return back()->withErrors(['scholarship' => 'scholarships.errors.suspended']);
        }
        $data = $this->validatedClubFields($request, $user, false);

        return $this->refusable(fn () => $scholarship->editByClub($user, $data));
    }

    public function closeScholarship(Request $request, Scholarship $scholarship): RedirectResponse
    {
        $user = $this->clubUser($request);
        $this->member($user, $scholarship);
        if ($user->isSuspended()) {
            return back()->withErrors(['scholarship' => 'scholarships.errors.suspended']);
        }

        return $this->refusable(fn () => $scholarship->closeByClub($user));
    }

    public function reopenScholarship(Request $request, Scholarship $scholarship): RedirectResponse
    {
        $user = $this->clubUser($request);
        $this->member($user, $scholarship);
        if ($user->isSuspended()) {
            return back()->withErrors(['scholarship' => 'scholarships.errors.suspended']);
        }

        return $this->refusable(fn () => $scholarship->reopenByClub($user));
    }

    // ---- The Contactfoot team: women's football mark on its own rows --------

    /**
     * An active admin marks one of the scholarships Contactfoot lists as women's football, or takes the mark off
     * (Scholarship::markWomensByTeam, audit_log). Other accounts 403; a club's scholarship 404 (its club marks it).
     */
    public function markWomens(Request $request, Scholarship $scholarship): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isActiveAdmin(), 403);
        abort_unless($scholarship->club_id === null, 404);
        $data = $request->validate(['is_womens' => ['required', 'boolean']], ['is_womens.*' => 'scholarships.errors.invalid']);

        return $this->refusable(fn () => $scholarship->markWomensByTeam($user, (bool) $data['is_womens']));
    }

    // ---- Helpers -------------------------------------------------------------

    private function own(Request $request, ScholarshipApplication $application): void
    {
        $user = $request->user();
        abort_if($user->isSuspended(), 403);
        // Someone else's line: 404, so ids of other players' lines are not revealed.
        abort_unless($application->user_id === $user->id, 404);
    }

    /** Players, guests' sessions and other roles never post: 403 (the page shows them no form). */
    private function clubUser(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isClub(), 403);

        return $user;
    }

    /** Scholarships of other clubs, and those Contactfoot lists, answer 404, so their ids are not revealed. */
    private function member(User $user, Scholarship $scholarship): void
    {
        abort_unless($scholarship->club_id !== null && $user->isMemberOf($scholarship->club_id), 404);
    }

    /** Runs a club action; a refused rule becomes a form error under "scholarship". */
    private function refusable(callable $action): RedirectResponse
    {
        try {
            $action();
        } catch (ScholarshipRefused $e) {
            return back()->withErrors(['scholarship' => 'scholarships.errors.'.$e->reason]);
        }

        return back();
    }

    /**
     * The club form, validated and cleaned (invisible characters out, runs of spaces as one), then each free text
     * through the checker so the error shows under its own field.
     *
     * @return array<string, mixed>
     */
    private function validatedClubFields(Request $request, User $user, bool $posting): array
    {
        $rules = [
            'institution' => ['required', 'string', 'max:'.Scholarship::MAX_INSTITUTION],
            'level' => ['required', 'string', Rule::in(array_keys(Scholarship::LEVEL_COUNTRIES)), Codes::rule('scholarship_levels')],
            'funding' => ['required', 'string', Codes::rule('scholarship_funding')],
            'deadline' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:'.today()->addYear()->toDateString()],
            'age_min' => ['nullable', 'integer', 'between:'.Scholarship::MIN_AGE.','.Scholarship::MAX_AGE],
            // A maximum alone is allowed ("up to age 20"): gte only when a minimum is given.
            'age_max' => ['nullable', 'integer', 'between:'.Scholarship::MIN_AGE.','.Scholarship::MAX_AGE, Rule::when($request->filled('age_min'), 'gte:age_min')],
            'description' => ['nullable', 'string', 'max:'.Scholarship::MAX_DESCRIPTION],
            'how_to_apply' => ['required', 'string', 'max:'.Scholarship::MAX_HOW_TO_APPLY],
            'is_womens' => ['boolean'],
        ];
        if ($posting) {
            $rules['club_id'] = ['required', 'integer', Rule::in($user->clubs()->pluck('clubs.id')->all())];
            $rules['free_declared'] = ['accepted'];
        }
        $data = $request->validate($rules, [
            'club_id.*' => 'scholarships.errors.invalid',
            'institution.required' => 'scholarships.errors.institution_required',
            'institution.*' => 'scholarships.errors.institution_invalid',
            'level.*' => 'scholarships.errors.level_required',
            'funding.*' => 'scholarships.errors.funding_required',
            'deadline.required' => 'scholarships.errors.deadline_required',
            'deadline.*' => 'scholarships.errors.club_deadline',
            'age_min.*' => 'scholarships.errors.age_range',
            'age_max.*' => 'scholarships.errors.age_range',
            'description.*' => 'scholarships.errors.too_long',
            'how_to_apply.required' => 'scholarships.errors.how_to_apply_required',
            'how_to_apply.*' => 'scholarships.errors.too_long',
            'free_declared.*' => 'scholarships.errors.free_required',
            'is_womens.*' => 'scholarships.errors.invalid',
        ]);

        // The institution is one line (TypedText::clean). B233: "About" and "How to apply" are free texts, as in News and
        // Trial days: line breaks, spaces and joiners stay as typed, only the direction characters go (B154); a text with
        // nothing visible left counts as empty.
        $clean = [];
        foreach (Scholarship::TEXTS as $field) {
            $text = is_string($data[$field] ?? null) ? $data[$field] : null;
            $clean[$field] = $field === 'institution' || TypedText::clean($text) === ''
                ? TypedText::clean($text)
                : trim(str_replace("\r\n", "\n", TypedText::withoutDirectionControls($text)));
        }
        $errors = [];
        if ($clean['institution'] === '') {
            $errors['institution'] = 'scholarships.errors.institution_required';
        }
        if ($clean['how_to_apply'] === '') {
            $errors['how_to_apply'] = 'scholarships.errors.how_to_apply_required';
        }
        foreach ($clean as $field => $text) {
            if (! isset($errors[$field]) && ($reason = Scholarship::textBlockReason([$text]))) {
                $errors[$field] = 'scholarships.errors.'.$reason;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'club_id' => isset($data['club_id']) ? (int) $data['club_id'] : null,
            'free_declared' => (bool) ($data['free_declared'] ?? false),
            'institution' => $clean['institution'],
            'level' => $data['level'],
            'funding' => $data['funding'],
            'deadline' => $data['deadline'],
            'age_min' => isset($data['age_min']) ? (int) $data['age_min'] : null,
            'age_max' => isset($data['age_max']) ? (int) $data['age_max'] : null,
            'description' => $clean['description'] === '' ? null : $clean['description'],
            'how_to_apply' => $clean['how_to_apply'],
            'is_womens' => (bool) ($data['is_womens'] ?? false),
        ];
    }

    /**
     * "Our scholarships" of a club or academy account: its clubs, why posting is refused (null when allowed) and the
     * scholarships of all its clubs with how many players track each one (a number, never who).
     *
     * @return array<string, mixed>
     */
    private function clubPanel(User $user): array
    {
        $clubs = $user->clubs()->orderBy('name')->get();
        $rank = ['hidden' => 0, 'open' => 1, 'unlisted' => 2, 'expired' => 3, 'closed' => 4, 'removed' => 5];
        $rows = Scholarship::whereIn('club_id', $clubs->pluck('id'))->with('club')->withCount('trackers')->get()
            ->map(fn (Scholarship $s) => $this->postedData($s, $user))
            ->sortBy([fn ($a, $b) => $rank[$a['state']] <=> $rank[$b['state']], ['deadline', 'asc'], ['id', 'asc']])
            ->values();

        return [
            'clubs' => $clubs->map(fn (Club $c) => ['id' => $c->id, 'name' => $c->name, 'verified' => $c->isVerified()])->values(),
            // Same staff and verification rule as the club pages (Club::recruitingFor): a verified club, not suspended.
            'block' => match (true) {
                $user->isSuspended() => 'suspended',
                $clubs->isEmpty() => 'no_club',
                Club::recruitingFor($user) === null => 'club_not_verified',
                default => null,
            },
            'posted' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    private function postedData(Scholarship $s, User $user): array
    {
        $active = ! $user->isSuspended();
        $verified = (bool) $s->club?->isVerified();
        // Hidden while Contactfoot checks a report, or removed by Contactfoot: the club only closes it (decisions.md 2026-12-29).
        $moderated = $s->status !== 'published';

        return [
            'id' => $s->id,
            'club_id' => $s->club_id,
            'club' => $s->club?->name,
            'institution' => $s->institution,
            'country' => $s->country,
            'level' => $s->level,
            'funding' => $s->funding,
            'deadline' => $s->deadline->toDateString(),
            'age_min' => $s->age_min,
            'age_max' => $s->age_max,
            'description' => $s->description,
            'how_to_apply' => $s->how_to_apply,
            'is_demo' => $s->is_demo,
            'is_womens' => $s->is_womens,
            'state' => $s->clubState(),
            'trackers' => (int) $s->trackers_count,
            'closed_on' => $s->closed_at?->toDateString(),
            'can_edit' => $active && $verified && ! $moderated,
            'can_close' => $active && $s->closed_at === null,
            'can_reopen' => $active && $verified && ! $moderated && $s->closed_at !== null && $s->deadline->gte(today()),
        ];
    }

    /** @return array<string, mixed> */
    private function applicationData(ScholarshipApplication $a): array
    {
        // A listed scholarship shows its current texts; a removed one keeps the copy made when tracked.
        $s = $a->scholarship;
        $deadline = $s?->deadline ?? $a->deadline;
        $daysLeft = $deadline ? (int) today()->diffInDays($deadline, false) : null;

        return [
            'id' => $a->id,
            'scholarship_id' => $a->scholarship_id,
            'institution' => $s?->institution ?? $a->institution,
            'level' => $s?->level ?? $a->level,
            'deadline' => $deadline?->toDateString(),
            'days_left' => $daysLeft,
            'status' => $a->status,
            // Why a tracked scholarship left the list: hidden or removed by Contactfoot after a report ("No longer
            // available", first: never why), closed by the club, deadline passed, or its club is no longer verified ("No
            // longer listed"); null while it is listed (and for lines added by hand, unless passed).
            'state' => match (true) {
                $s !== null && $s->status !== 'published' => 'unavailable',
                $s?->closed_at !== null => 'closed',
                $daysLeft !== null && $daysLeft < 0 => 'passed',
                $s !== null && $s->club_id !== null && ! ($s->free_declared && $s->club?->isVerified()) => 'unlisted',
                default => null,
            },
        ];
    }

    private function initials(string $name): string
    {
        $words = array_values(array_filter(preg_split('/\s+/u', $name) ?: [], fn ($w) => $w !== '' && mb_strtoupper(mb_substr($w, 0, 1)) !== mb_strtolower(mb_substr($w, 0, 1))));

        return Str::upper(mb_substr($words[0] ?? $name, 0, 1).mb_substr($words[1] ?? '', 0, 1));
    }
}
