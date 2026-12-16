<?php

namespace App\Http\Controllers;

use App\Models\Scholarship;
use App\Models\ScholarshipApplication;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My space › Scholarships (myspace_scholarship.png): five steps to a sports scholarship in the USA/Canada,
 * the open scholarships (Scholarship::publiclyVisible; today the prototype's demo universities, marked as
 * such) and the player's own tracker "My applications" (track a listed scholarship or add one by hand, then
 * set its status). Public page (decisions Q13): guests read it and are asked to sign in when they act.
 * The tracker is private: nothing is sent to the universities. Same rules as applying
 * (User::scholarshipBlockReason). Errors are translation keys (scholarships.errors.*; specs/45-scholarships.json).
 */
class ScholarshipsController extends Controller
{
    public const MAX_INSTITUTION = 120;

    public const MAX_LEVEL = 40;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $mode = match (true) {
            ! $user => 'guest',
            $user->isPlayer() => 'player',
            default => 'other',
        };

        $tracked = $mode === 'player'
            ? $user->scholarshipApplications()->with('scholarship')->get()
            : collect();
        $trackedIds = $tracked->pluck('scholarship_id')->filter()->all();

        $scholarships = Scholarship::publiclyVisible()->with('club')->orderBy('deadline')->orderBy('institution')->get();

        return Inertia::render('scholarships/index', [
            'stats' => OfferBoard::heroStats(),
            'mode' => $mode,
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
                'tracked' => in_array($s->id, $trackedIds, true),
                // Why "Track" is refused for this player (shown when clicked), null when allowed.
                'block' => $mode === 'player' && ! in_array($s->id, $trackedIds, true) ? $user->scholarshipBlockReason($s) : null,
            ])->values(),
            'demo' => $scholarships->contains('is_demo', true),
            'applications' => $tracked->map(fn (ScholarshipApplication $a) => $this->applicationData($a))
                ->sortBy([['deadline', 'asc'], ['id', 'asc']])->values(),
            // Why adding a scholarship by hand is refused (players only), null when allowed.
            'block' => $mode === 'player' ? $user->scholarshipBlockReason() : null,
            'options' => [
                'statuses' => Codes::list('scholarship_statuses'),
                'today' => today()->toDateString(),
                'maxInstitution' => self::MAX_INSTITUTION,
                'maxLevel' => self::MAX_LEVEL,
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

    private function own(Request $request, ScholarshipApplication $application): void
    {
        $user = $request->user();
        abort_if($user->isSuspended(), 403);
        // Someone else's line: 404, so ids of other players' lines are not revealed.
        abort_unless($application->user_id === $user->id, 404);
    }

    /** @return array<string, mixed> */
    private function applicationData(ScholarshipApplication $a): array
    {
        // A listed scholarship shows its current texts; a removed one keeps the copy made when tracked.
        $deadline = $a->scholarship?->deadline ?? $a->deadline;

        return [
            'id' => $a->id,
            'scholarship_id' => $a->scholarship_id,
            'institution' => $a->scholarship?->institution ?? $a->institution,
            'level' => $a->scholarship?->level ?? $a->level,
            'deadline' => $deadline?->toDateString(),
            'days_left' => $deadline ? (int) today()->diffInDays($deadline, false) : null,
            'status' => $a->status,
        ];
    }

    private function initials(string $name): string
    {
        $words = array_values(array_filter(preg_split('/\s+/u', $name) ?: [], fn ($w) => $w !== '' && mb_strtoupper(mb_substr($w, 0, 1)) !== mb_strtolower(mb_substr($w, 0, 1))));

        return Str::upper(mb_substr($words[0] ?? $name, 0, 1).mb_substr($words[1] ?? '', 0, 1));
    }
}
