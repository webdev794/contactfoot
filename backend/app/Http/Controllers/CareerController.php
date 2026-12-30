<?php

namespace App\Http\Controllers;

use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\CoachCareerEntry;
use App\Models\CoachDiploma;
use App\Models\CoachProfile;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\CareerChecks;
use App\Services\Codes;
use App\Services\OfferBoard;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My space › My career (myspace_mycareer.png). Players add, edit and delete their own career entries.
 * A player only ever declares: the verification level (trial day / club confirmed) is set by a club or
 * Contactfoot (CareerEntry::setVerificationLevel), never from this controller. Editing a checked entry
 * makes it "declared" again. Other roles and guests get a message.
 * Coaches (decisions.md 2026-12-24) add, edit and delete their coaching career (CoachCareerEntry: club or team, role,
 * team, country, level, years or "still held", achievements), declared too; rules in the model (texts cleaned and
 * checked on every save), ownership checked here (the policies are not changed for it). Under-18 coaches keep their
 * entries private: Network › Coaches never lists an under-18 (CoachProfile::inDirectory).
 * Administration part 3c (decisions.md 2026-12-28): a player's "Request a check" goes to the verified club named on a club
 * season or development year (CareerChecks); each entry shows where its check stands. Members of a verified club (not
 * suspended) get the club's "Career confirmations" here instead (mode club; an unverified club an explanation): they
 * confirm or reject the entries that name their club (confirm()). The team checks entries at trial days in
 * Administration › Career checks.
 * Validation errors are translation keys (career.errors.*, coach_career.errors.*; scripts/i18n/specs/41-career.json,
 * 73-coach-career.json).
 */
class CareerController extends Controller
{
    public const MIN_YEAR = 1950;

    public const MAX_ENTRIES = 50;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $club = Club::recruitingFor($user);
        $mode = match (true) {
            ! $user => 'guest',
            $user->isPlayer() => 'player',
            $user->isCoach() => 'coach',
            $club !== null => 'club',
            $user->isClub() => 'club_unverified',
            default => 'other',
        };
        $profile = $mode === 'player' ? $user->playerProfile : null;
        $entries = $profile ? $profile->careerEntries()->orderByDesc('id')->get() : collect();
        $checks = $profile ? CareerChecks::forPlayer($profile, $entries) : [];

        return Inertia::render('career/index', [
            'stats' => OfferBoard::heroStats(),
            'mode' => $mode,
            'role' => $user?->role,
            'entries' => $entries->map(fn (CareerEntry $e) => [...$this->entryData($e), 'check' => $checks[$e->id] ?? null])->values()->all(),
            'options' => [
                'types' => Codes::list('career_entry_types'),
                'minYear' => $this->minYear($profile),
                'maxYear' => (int) today()->year,
                'maxEndYear' => (int) today()->year + 1,
                'maxEntries' => self::MAX_ENTRIES,
            ],
            'coach' => $mode === 'coach' ? $this->coachPage($user) : null,
            // Members of a verified club: its Career confirmations (CareerChecks::forClub).
            'club' => $club !== null && $mode === 'club' ? ['name' => TypedText::clean($club->name), ...CareerChecks::forClub($club), 'maxRows' => CareerChecks::MAX_ROWS] : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->player($request);
        $profile = $user->playerProfile()->first();
        if ($profile && $profile->careerEntries()->count() >= self::MAX_ENTRIES) {
            throw ValidationException::withMessages(['club_name' => 'career.errors.too_many']);
        }
        $data = $this->validated($request, $profile);
        // First entry before the passport was saved: create the passport with the account name.
        $profile ??= PlayerProfile::create(['user_id' => $user->id, 'name' => $user->name]);

        $entry = new CareerEntry($data);
        $entry->player_profile_id = $profile->id;
        $entry->save(); // verification_level stays at its default, "declared"

        return back();
    }

    public function update(Request $request, CareerEntry $entry): RedirectResponse
    {
        $this->player($request);
        Gate::authorize('update', $entry);
        $entry->fill($this->validated($request, $entry->playerProfile));
        if ($entry->isDirty()) {
            // What was checked is no longer what is shown: back to "declared", any check request dropped.
            $entry->forceFill(['verification_level' => 'declared', 'verification_requested_at' => null]);
            $entry->save();
        }

        return back();
    }

    public function destroy(Request $request, CareerEntry $entry): RedirectResponse
    {
        $this->player($request);
        Gate::authorize('delete', $entry);
        $entry->delete();

        return back();
    }

    /**
     * "Request a check": the club named on a season or development year sees it in its Career confirmations (CareerChecks);
     * the team can check any entry at a trial day. Not for an entry the club already confirmed.
     */
    public function requestCheck(Request $request, CareerEntry $entry): RedirectResponse
    {
        $this->player($request);
        Gate::authorize('update', $entry);
        if ($entry->verification_level !== 'club_confirmed' && ! $entry->verification_requested_at) {
            $entry->requestVerification();
        }

        return back();
    }

    /** A member of a verified club confirms or rejects an entry naming the club, as the page showed it (CareerChecks). */
    public function confirm(Request $request, string $entry): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(CareerChecks::DECISIONS)],
            'version' => ['required', 'string', 'max:40'],
        ], [
            'decision.*' => 'career.errors.check_changed',
            'version.*' => 'career.errors.check_changed',
        ]);
        CareerChecks::decide($request->user(), (int) $entry, $data['decision'], $data['version']);

        return back();
    }

    /** A coach adds an entry to their coaching career (the first one creates the coach passport, as for players). */
    public function storeCoach(Request $request): RedirectResponse
    {
        $user = $this->coach($request);
        $profile = $user->coachProfile()->first();
        if ($profile && $profile->careerEntries()->reorder()->count() >= self::MAX_ENTRIES) {
            throw ValidationException::withMessages(['club_name' => 'career.errors.too_many']);
        }
        $data = $this->validatedCoach($request, $profile);
        $profile ??= CoachProfile::create(['user_id' => $user->id, 'name' => TypedText::clean($user->name)]);

        $profile->careerEntries()->create($data); // verification_level stays at its default, "declared"

        return back();
    }

    /** A coach edits one of their own entries; the model makes a checked entry "declared" again when it changes. */
    public function updateCoach(Request $request, CoachCareerEntry $coachEntry): RedirectResponse
    {
        $user = $this->coach($request);
        $this->ownCoachEntry($user, $coachEntry);
        $coachEntry->fill($this->validatedCoach($request, $coachEntry->coachProfile));
        $coachEntry->save();

        return back();
    }

    public function destroyCoach(Request $request, CoachCareerEntry $coachEntry): RedirectResponse
    {
        $user = $this->coach($request);
        $this->ownCoachEntry($user, $coachEntry);
        $coachEntry->delete();

        return back();
    }

    /** "Request a check" on a coaching career entry: the team sees it on Administration › Career checks (coaches). */
    public function requestCoachCheck(Request $request, CoachCareerEntry $coachEntry): RedirectResponse
    {
        $user = $this->coach($request);
        $this->ownCoachEntry($user, $coachEntry);
        $coachEntry->requestCheck();

        return back();
    }

    private function player(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isPlayer(), 403);
        abort_if($user->isSuspended(), 403);

        return $user;
    }

    /** Validated entry fields (only these are ever filled; the level and the check request never are). */
    private function validated(Request $request, ?PlayerProfile $profile): array
    {
        $min = $this->minYear($profile);
        $max = (int) today()->year;
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:'.$min, 'max:'.$max],
            'end_year' => ['nullable', 'integer', 'gte:year', 'max:'.($max + 1)],
            'type' => ['required', 'string', Codes::rule('career_entry_types')],
            'club_name' => ['required', 'string', 'max:120'],
            'matches' => ['nullable', 'integer', 'between:0,999'],
            'goals' => ['nullable', 'integer', 'between:0,999'],
            'assists' => ['nullable', 'integer', 'between:0,999'],
            'details' => ['nullable', 'string', 'max:200'],
        ], [
            'required' => 'career.errors.required',
            'integer' => 'career.errors.number',
            'between' => 'career.errors.number',
            'string' => 'career.errors.invalid',
            'in' => 'career.errors.invalid_choice',
            'max' => 'career.errors.too_long',
            'year.min' => $profile?->date_of_birth ? 'career.errors.before_birth' : 'career.errors.year_range',
            'year.max' => 'career.errors.future_year',
            'end_year.gte' => 'career.errors.end_before_start',
            'end_year.max' => 'career.errors.future_year',
        ]);

        $club = TypedText::clean($data['club_name']);
        if (! preg_match('/[\p{L}\p{N}]/u', $club)) {
            throw ValidationException::withMessages(['club_name' => 'career.errors.required']);
        }
        $details = TypedText::clean($data['details'] ?? null);
        $start = (int) $data['year'];
        $end = isset($data['end_year']) ? (int) $data['end_year'] : null;

        return [
            'year' => $start,
            // Stored as "2025/26" (next year) or "2019/2022"; none when it is a single year.
            'season' => $end === null || $end === $start ? null
                : ($end === $start + 1 ? $start.'/'.substr((string) $end, -2) : $start.'/'.$end),
            'type' => $data['type'],
            // Cleaned as shown to clubs and the team (one line, no invisible or direction characters).
            'club_name' => $club,
            'title' => $details === '' ? null : $details,
            'matches' => $data['matches'] ?? null,
            'goals' => $data['goals'] ?? null,
            'assists' => $data['assists'] ?? null,
        ];
    }

    /** The signed-in coach, not suspended (as the passport and the players' entries). */
    private function coach(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isCoach(), 403);
        abort_if($user->isSuspended(), 403);

        return $user;
    }

    /** Only the coach whose passport holds the entry changes it (no policy for coach entries: the rule lives here). */
    private function ownCoachEntry(User $user, CoachCareerEntry $entry): void
    {
        abort_unless($entry->coachProfile?->user_id === $user->id, 403);
    }

    /**
     * The coach's page: their entries (with the check level: declared or checked by the team, and their check request), whether the career is shown on
     * Network › Coaches (the passport listed there: CoachProfile::inDirectory, never an under-18), the under-18 notice
     * and the form's options.
     *
     * @return array<string, mixed>
     */
    private function coachPage(User $user): array
    {
        $profile = $user->coachProfile()->first();

        return [
            'entries' => $profile ? $profile->careerEntries()->get()->map(fn (CoachCareerEntry $e) => $e->ownerData())->all() : [],
            // Diplomas and licences beyond the main licence (decisions.md 2026-12-30), with the team's decision.
            'diplomas' => $profile ? $profile->diplomas()->get()->map(fn (CoachDiploma $d) => $d->ownerData())->all() : [],
            'hasProfile' => $profile !== null,
            'inDirectory' => $profile !== null && CoachProfile::inDirectory()->whereKey($profile->id)->exists(),
            'minor' => $user->isMinor(),
            'hasGuardian' => $user->isMinor() && $user->hasLinkedGuardian(),
            // The form starts on the coach's passport speciality and country (the latest entry's country once there is one).
            'speciality' => $profile?->speciality,
            'country' => $profile?->residence_country ?? $profile?->origin_country,
            'options' => [
                'roles' => Codes::positionsFor('coach'),
                'teamCategories' => Codes::list('coach_team_categories'),
                'ageGroups' => Codes::list('youth_age_groups'),
                'levels' => Codes::list('offer_levels'),
                'countries' => array_map(fn ($c) => ['code' => $c['code'], 'continent' => $c['continent']], Codes::entries('countries')),
                'continents' => Codes::list('continents'),
                'minYear' => $this->minYear($profile),
                'maxYear' => (int) today()->year,
                'maxEntries' => self::MAX_ENTRIES,
                'maxClub' => CoachCareerEntry::MAX_CLUB,
                'maxAchievements' => CoachCareerEntry::MAX_ACHIEVEMENTS,
                'maxDiplomas' => CoachDiploma::MAX,
                'maxDiplomaText' => CoachDiploma::MAX_TEXT,
                'maxDocumentKb' => CoachDiploma::MAX_KB,
            ],
        ];
    }

    /**
     * A coach's entry from the form: only these fields are ever filled (never the check level or the passport). A role
     * still held ("is_current") has no end year; the two texts are cleaned and checked for money, "guaranteed" promises
     * and outside contacts in the same pass as the other fields, so the form shows every message at once (the model
     * checks again on save).
     *
     * @return array<string, mixed>
     */
    private function validatedCoach(Request $request, ?CoachProfile $profile): array
    {
        $min = $this->minYear($profile);
        $max = (int) today()->year;
        $validator = Validator::make($request->all(), [
            'start_year' => ['required', 'integer', 'min:'.$min, 'max:'.$max],
            'is_current' => ['sometimes', 'boolean'],
            // Ignored for a role still held; an ended role ended this year at the latest.
            'end_year' => ['exclude_if:is_current,true', 'nullable', 'integer', 'gte:start_year', 'max:'.$max],
            'club_name' => ['required', 'string', 'max:'.CoachCareerEntry::MAX_CLUB],
            'role' => ['required', 'string', Rule::in(Codes::positionsFor('coach'))],
            'team_category' => ['required', 'string', Codes::rule('coach_team_categories')],
            'age_group' => ['exclude_unless:team_category,youth', 'required', 'string', Codes::rule('youth_age_groups')],
            'country' => ['required', 'string', Codes::rule('countries')],
            'level' => ['nullable', 'string', Codes::rule('offer_levels')],
            'achievements' => ['nullable', 'string', 'max:'.CoachCareerEntry::MAX_ACHIEVEMENTS],
        ], [
            'required' => 'career.errors.required',
            'string' => 'career.errors.invalid',
            'boolean' => 'career.errors.invalid',
            'in' => 'career.errors.invalid_choice',
            'max' => 'career.errors.too_long',
            'start_year.integer' => 'coach_career.errors.year',
            'end_year.integer' => 'coach_career.errors.year',
            'start_year.min' => $profile?->date_of_birth ? 'career.errors.before_birth' : 'career.errors.year_range',
            'start_year.max' => 'career.errors.future_year',
            'end_year.gte' => 'career.errors.end_before_start',
            'end_year.max' => 'coach_career.errors.end_future',
            'age_group.required' => 'coach_career.errors.age_group',
        ]);
        // The texts as they will be shown (one line, no invisible or direction characters), read by the checker.
        $validator->after(function ($v) use ($request) {
            $club = $request->input('club_name');
            if (is_string($club) && ! $v->errors()->has('club_name')) {
                $club = TypedText::clean($club);
                if (! preg_match('/[\p{L}\p{N}]/u', $club)) {
                    $v->errors()->add('club_name', 'career.errors.required');
                } elseif ($reason = CoachCareerEntry::textBlockReason($club)) {
                    $v->errors()->add('club_name', 'coach_career.errors.'.$reason);
                }
            }
            $achievements = $request->input('achievements');
            if (is_string($achievements) && ! $v->errors()->has('achievements')
                && ($reason = CoachCareerEntry::textBlockReason(TypedText::clean($achievements), true))) {
                $v->errors()->add('achievements', 'coach_career.errors.'.$reason);
            }
        });
        $data = $validator->validate();

        $current = (bool) ($data['is_current'] ?? false);
        $start = (int) $data['start_year'];
        $end = ! $current && isset($data['end_year']) ? (int) $data['end_year'] : null;
        $club = TypedText::clean($data['club_name']);
        $achievements = TypedText::clean($data['achievements'] ?? null);

        return [
            'start_year' => $start,
            'end_year' => $end === $start ? null : $end,
            'is_current' => $current,
            'club_name' => $club,
            'role' => $data['role'],
            'team_category' => $data['team_category'],
            'age_group' => $data['team_category'] === 'youth' ? $data['age_group'] : null,
            'country' => $data['country'],
            'level' => $data['level'] ?? null,
            'achievements' => $achievements === '' ? null : $achievements,
        ];
    }

    /** No entry before the player or coach was born (or before 1950 when there is no date of birth yet). */
    private function minYear(PlayerProfile|CoachProfile|null $profile): int
    {
        return max(self::MIN_YEAR, (int) ($profile?->date_of_birth?->year ?? self::MIN_YEAR));
    }

    /** Last year of a season string ("2025/26" -> 2026, "2019/2022" -> 2022). */
    public static function endYear(CareerEntry $entry): ?int
    {
        if (! $entry->season || ! preg_match('#^(\d{4})/(\d{2}|\d{4})$#', $entry->season, $m)) {
            return null;
        }
        if (strlen($m[2]) === 4) {
            return (int) $m[2];
        }
        $end = intdiv((int) $m[1], 100) * 100 + (int) $m[2];

        return $end < (int) $m[1] ? $end + 100 : $end;
    }

    private function entryData(CareerEntry $e): array
    {
        return [
            'id' => $e->id,
            'year' => $e->year,
            'end_year' => self::endYear($e),
            'type' => $e->type,
            'club_name' => $e->club_name,
            'details' => $e->title,
            'matches' => $e->matches,
            'goals' => $e->goals,
            'assists' => $e->assists,
            'level' => $e->verification_level ?? 'declared',
            'check_requested' => $e->verification_requested_at !== null,
        ];
    }
}
