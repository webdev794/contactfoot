<?php

namespace App\Services;

use App\Exceptions\TrialDayRefused;
use App\Http\Controllers\CareerController;
use App\Models\AuditLog;
use App\Models\CareerEntry;
use App\Models\TrialDayCareerCheck;
use App\Models\TrialDayRegistration;
use App\Models\User;
use App\Notifications\TrialDayAttendanceNotice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Trial days: attendance (decisions.md 2026-12-30). What the organising club sees and does after its event, and what the
 * player (and a guardian whose link counts) sees.
 *
 * - The club marks each registered player present or absent (TrialDayRegistration::markAttendance) from the day after the
 *   event for ATTENDANCE_DAYS days, and can change it until then.
 * - For a player marked present, the club sees the career entries the player asked to be checked (only while the player's
 *   age may be known to clubs: CareerChecks::visibleProfiles, so an under-18 only with a guardian link that counts) and
 *   checks each one it checked at the event (check / uncheck): the entry reads "Checked at a trial day" while the check
 *   counts (TrialDayCareerCheck::counts). A check applies to the version of the entry the page showed; anything else gets
 *   trial_days.errors.check_changed. A check the team undid (Administration › Career checks) can't be made again.
 * - audit_log trial_day.career_checked / trial_day.career_unchecked; bell entry_checked to the player.
 */
final class TrialDayAttendance
{
    /** What the club's staff see about one registered player after the event. */
    public static function forClub(TrialDayRegistration $r, bool $visible): array
    {
        $present = $r->attendance === TrialDayRegistration::PRESENT;
        $profile = $r->user?->playerProfile;
        $entries = $present && $visible && $profile
            ? $profile->careerEntries()->reorder()->whereNotNull('verification_requested_at')->orderByDesc('year')->orderByDesc('id')->get()
            : collect();
        $checks = $entries->isEmpty() ? collect() : $r->careerChecks()->whereIn('career_entry_id', $entries->pluck('id'))->get()->keyBy('career_entry_id');

        return [
            'attendance' => $r->attendance,
            'attendance_on' => $r->attendance_marked_at?->toIso8601String(),
            'entries' => $entries->map(function (CareerEntry $e) use ($checks) {
                $c = $checks->get($e->id);

                return [
                    'id' => $e->id,
                    'version' => $e->factsVersion(),
                    'year' => $e->year,
                    'end_year' => CareerController::endYear($e),
                    'type' => $e->type,
                    'club_name' => TypedText::clean($e->club_name),
                    'details' => TypedText::clean($e->title) ?: null,
                    'matches' => $e->matches,
                    'goals' => $e->goals,
                    'assists' => $e->assists,
                    'level' => $e->verification_level ?? 'declared',
                    'state' => match (true) {
                        $c === null || $c->entry_version !== $e->factsVersion() => 'open',
                        $c->undone_at !== null => 'undone',
                        default => 'checked',
                    },
                ];
            })->values()->all(),
        ];
    }

    /** The club checked the entry at its event. @throws TrialDayRefused|AuthorizationException */
    public static function check(User $member, TrialDayRegistration $registration, int $entryId, string $version): void
    {
        $entry = DB::transaction(function () use ($member, $registration, $entryId, $version) {
            [$registration, $entry] = self::guard($member, $registration, $entryId, $version);
            $existing = TrialDayCareerCheck::where('trial_day_registration_id', $registration->id)->where('career_entry_id', $entry->id)->first();
            if ($existing?->undone_at !== null && $existing?->entry_version === $entry->factsVersion()) {
                throw new TrialDayRefused('check_undone');
            }
            if ($existing !== null && $existing->undone_at === null) {
                return null; // already checked: nothing to do
            }
            $existing?->delete(); // an undone check of an older version (rows of older versions are deleted, this is a guard)
            TrialDayCareerCheck::create([
                'trial_day_registration_id' => $registration->id,
                'career_entry_id' => $entry->id,
                'entry_version' => $entry->factsVersion(),
                'checked_by' => $member->id,
                'checked_at' => now(),
            ]);
            $entry->refreshVerificationLevel();
            AuditLog::record($member, 'trial_day.career_checked', $entry, ['trial_day_id' => $registration->trial_day_id, 'registration_id' => $registration->id]);

            return $entry;
        });
        if ($entry && $registration->user) {
            $registration->user->notify(new TrialDayAttendanceNotice('entry_checked', $registration->trialDay, null, $entry));
        }
    }

    /** The club takes its check back (inside the window). @throws TrialDayRefused|AuthorizationException */
    public static function uncheck(User $member, TrialDayRegistration $registration, int $entryId, string $version): void
    {
        DB::transaction(function () use ($member, $registration, $entryId, $version) {
            [$registration, $entry] = self::guard($member, $registration, $entryId, $version);
            $existing = TrialDayCareerCheck::where('trial_day_registration_id', $registration->id)->where('career_entry_id', $entry->id)->whereNull('undone_at')->first();
            if ($existing === null) {
                return;
            }
            $existing->delete();
            $entry->refreshVerificationLevel();
            AuditLog::record($member, 'trial_day.career_unchecked', $entry, ['trial_day_id' => $registration->trial_day_id, 'registration_id' => $registration->id]);
        });
    }

    /**
     * The common rules of check / uncheck: a non-suspended member of the organising club, inside the window, the player
     * marked present, the entry is the player's, has a check request, the player is visible to clubs, and the version is
     * the one the page showed.
     *
     * @return array{0: TrialDayRegistration, 1: CareerEntry}
     */
    private static function guard(User $member, TrialDayRegistration $registration, int $entryId, string $version): array
    {
        $registration = TrialDayRegistration::with(['trialDay.club', 'user.playerProfile'])->findOrFail($registration->id);
        $day = $registration->trialDay;
        if (! $day || $member->isSuspended() || ! $member->isClub() || ! $member->isMemberOf($day->club_id)) {
            throw new AuthorizationException('Only the organising club\'s members check entries at its trial day.');
        }
        if ($reason = $registration->attendanceBlockReason()) {
            throw new TrialDayRefused($reason);
        }
        if ($registration->attendance !== TrialDayRegistration::PRESENT) {
            throw new TrialDayRefused('attendance_not_present');
        }
        $profile = $registration->user?->playerProfile;
        $entry = $profile === null ? null : CareerEntry::whereKey($entryId)->lockForUpdate()
            ->where('player_profile_id', $profile->id)
            ->whereNotNull('verification_requested_at')
            ->whereIn('player_profile_id', CareerChecks::visibleProfiles()->select('id'))
            ->first();
        if ($entry === null || ! hash_equals($entry->factsVersion(), $version)) {
            throw new TrialDayRefused('check_changed');
        }

        return [$registration, $entry];
    }

    /**
     * The player's (or a ward's) registrations whose event is over or whose attendance is marked, latest first, with the
     * attendance and the club that marked it (never the staff member). @return list<array<string, mixed>>
     */
    public static function pastFor(User $player, int $limit = 20): array
    {
        return TrialDayRegistration::where('user_id', $player->id)->where('status', 'registered')
            ->where(fn ($q) => $q->whereNotNull('attendance')->orWhereHas('trialDay', fn ($d) => $d->whereDate('event_date', '<', today())))
            ->with('trialDay.club')->get()
            ->sortByDesc(fn (TrialDayRegistration $r) => [$r->trialDay?->event_date?->toDateString(), $r->id])
            ->take($limit)
            ->map(fn (TrialDayRegistration $r) => [
                'id' => $r->trialDay->id,
                'title' => $r->trialDay->title,
                'city' => $r->trialDay->city,
                'date' => $r->trialDay->event_date?->toDateString(),
                'club' => TypedText::clean($r->trialDay->club?->name),
                'status' => $r->trialDay->status,
                'attendance' => $r->attendance,
                'attendance_on' => $r->attendance_marked_at?->toIso8601String(),
                'attendance_until' => $r->attendanceUntil(),
            ])->values()->all();
    }
}
