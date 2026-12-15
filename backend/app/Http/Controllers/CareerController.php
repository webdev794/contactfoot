<?php

namespace App\Http\Controllers;

use App\Models\CareerEntry;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My space › My career (myspace_mycareer.png). Players add, edit and delete their own career entries.
 * A player only ever declares: the verification level (trial day / club confirmed) is set by a club or
 * Contactfoot (CareerEntry::setVerificationLevel), never from this controller. Editing a checked entry
 * makes it "declared" again. Coaches, other roles and guests get a message.
 * Validation errors are translation keys (career.errors.*; scripts/i18n/specs/41-career.json).
 */
class CareerController extends Controller
{
    public const MIN_YEAR = 1950;

    public const MAX_ENTRIES = 50;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $mode = match (true) {
            ! $user => 'guest',
            $user->isPlayer() => 'player',
            $user->isCoach() => 'coach',
            default => 'other',
        };
        $profile = $mode === 'player' ? $user->playerProfile : null;

        return Inertia::render('career/index', [
            'stats' => OfferBoard::heroStats(),
            'mode' => $mode,
            'role' => $user?->role,
            'entries' => $profile ? $profile->careerEntries()->orderByDesc('id')->get()->map(fn (CareerEntry $e) => $this->entryData($e))->all() : [],
            'options' => [
                'types' => Codes::list('career_entry_types'),
                'minYear' => $this->minYear($profile),
                'maxYear' => (int) today()->year,
                'maxEndYear' => (int) today()->year + 1,
                'maxEntries' => self::MAX_ENTRIES,
            ],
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

    /** "Request a check": recorded on the entry; the review by clubs / Contactfoot is not built yet. */
    public function requestCheck(Request $request, CareerEntry $entry): RedirectResponse
    {
        $this->player($request);
        Gate::authorize('update', $entry);
        if ($entry->verification_level === 'declared' && ! $entry->verification_requested_at) {
            $entry->requestVerification();
        }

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

        $start = (int) $data['year'];
        $end = isset($data['end_year']) ? (int) $data['end_year'] : null;

        return [
            'year' => $start,
            // Stored as "2025/26" (next year) or "2019/2022"; none when it is a single year.
            'season' => $end === null || $end === $start ? null
                : ($end === $start + 1 ? $start.'/'.substr((string) $end, -2) : $start.'/'.$end),
            'type' => $data['type'],
            'club_name' => trim($data['club_name']),
            'title' => filled($data['details'] ?? null) ? trim($data['details']) : null,
            'matches' => $data['matches'] ?? null,
            'goals' => $data['goals'] ?? null,
            'assists' => $data['assists'] ?? null,
        ];
    }

    /** No entry before the player was born (or before 1950 when there is no date of birth yet). */
    private function minYear(?PlayerProfile $profile): int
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
