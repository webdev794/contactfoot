<?php

namespace App\Models;

use App\Exceptions\TrialDayRefused;
use App\Models\Concerns\ValidatesCodes;
use App\Notifications\TrialDayAttendanceNotice;
use App\Notifications\TrialDayNotice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * One player's registration for one trial day (unique trial day + player, also in the database).
 * status: registered | withdrawn (the player may register again while the event is open and not full).
 *
 * Same rules as applying (User::trialDayBlockReason, checked on every insert and in register()): players only, an open
 * event, a date of birth, inside the event's age range (Q16), a consented guardian for under-18s (Guardian::scopeCounting),
 * and a free place. The club's members get a bell (no player data in it) and see the registration on the page (name,
 * age, position, country, as for applications); the player's consented guardians get a copy (bell).
 *
 * Attendance (decisions.md 2026-12-30): after the event, the organising club marks the player present or absent
 * (markAttendance; attendance null = not marked). Marked present, the club may check the career entries the player asked
 * to be checked (TrialDayCareerCheck, TrialDayAttendance::check).
 */
class TrialDayRegistration extends Model
{
    use ValidatesCodes;

    public const PRESENT = 'present';

    public const ABSENT = 'absent';

    public const ATTENDANCE = [self::PRESENT, self::ABSENT];

    /** Days after the event day during which the club marks (and changes) attendance and checks entries. */
    public const ATTENDANCE_DAYS = 14;

    protected $fillable = ['trial_day_id', 'user_id'];

    /** Who marked it stays internal (the player and "Copy my data" see the club). */
    protected $hidden = ['attendance_marked_by'];

    protected array $codeFields = ['status' => 'trial_day_registration_statuses'];

    protected $attributes = ['status' => 'registered'];

    protected function casts(): array
    {
        return ['registered_at' => 'datetime', 'withdrawn_at' => 'datetime', 'attendance_marked_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Rules on EVERY insert, not only in register().
        static::creating(function (TrialDayRegistration $registration) {
            $user = User::find($registration->user_id);
            $day = TrialDay::find($registration->trial_day_id);
            if (! $user || ! $day) {
                throw new TrialDayRefused('trial_day_closed');
            }
            if ($reason = $user->trialDayBlockReason($day)) {
                throw new TrialDayRefused($reason);
            }
            $registration->registered_at ??= now();
        });
    }

    public function trialDay(): BelongsTo
    {
        return $this->belongsTo(TrialDay::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The organising club's checks of this player's career entries at the event. */
    public function careerChecks(): HasMany
    {
        return $this->hasMany(TrialDayCareerCheck::class);
    }

    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'attendance_marked_by');
    }

    /**
     * Registers the player (or registers again after withdrawing). The places are counted inside a transaction, so
     * two players can't take the last place at the same time.
     *
     * @throws TrialDayRefused
     */
    public static function register(User $user, TrialDay $day): self
    {
        $registration = DB::transaction(function () use ($user, $day) {
            // A no-op write first: takes SQLite's write lock (MySQL: the event row's lock) until the end of the
            // transaction, so the places are counted by one registration at a time.
            DB::table('trial_days')->where('id', $day->id)->update(['capacity' => DB::raw('capacity')]);
            $day->refresh();
            if ($reason = $user->trialDayBlockReason($day)) {
                throw new TrialDayRefused($reason);
            }
            $existing = static::where('trial_day_id', $day->id)->where('user_id', $user->id)->first();
            if ($existing) {
                $existing->forceFill(['status' => 'registered', 'registered_at' => now(), 'withdrawn_at' => null])->save();

                return $existing;
            }

            return static::create(['trial_day_id' => $day->id, 'user_id' => $user->id]);
        });

        Notification::send($day->club?->members ?? [], new TrialDayNotice('registered', $day));
        Notification::send($user->countingGuardians()->get(), new TrialDayNotice('ward_registered', $day, $user));

        return $registration;
    }

    /** The player withdraws (the place is free again). Not once the event day is over (attendance is then the club's). */
    public function withdraw(): void
    {
        if ($this->status !== 'registered') {
            throw new TrialDayRefused('not_registered');
        }
        $date = $this->trialDay?->event_date;
        if ($this->attendance !== null || ($date !== null && $date->lt(today()))) {
            throw new TrialDayRefused('trial_day_closed');
        }
        $this->forceFill(['status' => 'withdrawn', 'withdrawn_at' => now()])->save();
    }

    /**
     * Why the organising club can't mark attendance (or check entries) for this registration now, or null. Codes:
     * attendance_cancelled (cancelled event), edit_review (hidden or removed by the team), club_not_verified,
     * attendance_not_yet (from the day after the event), attendance_closed (ATTENDANCE_DAYS after the event day),
     * not_registered (withdrawn).
     */
    public function attendanceBlockReason(): ?string
    {
        $day = $this->trialDay;
        $date = $day?->event_date;

        return match (true) {
            $day === null || $day->status === 'cancelled' => 'attendance_cancelled',
            $day->status !== 'published' => 'edit_review',
            ! Club::find($day->club_id)?->isVerified() => 'club_not_verified',
            $date === null || $date->gte(today()) => 'attendance_not_yet',
            $date->copy()->addDays(self::ATTENDANCE_DAYS)->lt(today()) => 'attendance_closed',
            $this->status !== 'registered' => 'not_registered',
            default => null,
        };
    }

    /** The last day the club can mark attendance (Y-m-d), or null. */
    public function attendanceUntil(): ?string
    {
        return $this->trialDay?->event_date?->copy()->addDays(self::ATTENDANCE_DAYS)->toDateString();
    }

    /**
     * A non-suspended member of the organising club marks the player present or absent (changeable inside the window).
     * Absent drops the club's checks of the player's entries made at this event (not the ones the team undid: they stay
     * as the team left them). audit_log "trial_day.attendance"; bell to the player and their counting guardians. Returns
     * false when nothing changed.
     *
     * @throws AuthorizationException not a (non-suspended) member of the organising club
     * @throws TrialDayRefused attendanceBlockReason()'s codes
     */
    public function markAttendance(User $member, string $attendance): bool
    {
        $day = $this->trialDay;
        if (! $day || $member->isSuspended() || ! $member->isClub() || ! $member->isMemberOf($day->club_id)) {
            throw new AuthorizationException('Only the organising club\'s members mark attendance.');
        }
        if (! in_array($attendance, self::ATTENDANCE, true)) {
            throw new TrialDayRefused('invalid');
        }
        $changed = DB::transaction(function () use ($member, $attendance) {
            $this->refresh();
            if ($reason = $this->attendanceBlockReason()) {
                throw new TrialDayRefused($reason);
            }
            if ($this->attendance === $attendance) {
                return false;
            }
            $from = $this->attendance;
            $this->forceFill(['attendance' => $attendance, 'attendance_marked_at' => now(), 'attendance_marked_by' => $member->id])->save();
            AuditLog::record($member, 'trial_day.attendance', $this, ['attendance' => $attendance, 'from' => $from, 'trial_day_id' => $this->trial_day_id]);
            $entryIds = $this->careerChecks()->pluck('career_entry_id')->all();
            if ($attendance === self::ABSENT) {
                $this->careerChecks()->whereNull('undone_at')->delete();
            }
            foreach (CareerEntry::whereIn('id', $entryIds)->get() as $entry) {
                $entry->refreshVerificationLevel();
            }

            return true;
        });
        if ($changed && $this->user) {
            $day = $this->trialDay;
            $this->user->notify(new TrialDayAttendanceNotice($attendance, $day));
            Notification::send($this->user->countingGuardians()->get(), new TrialDayAttendanceNotice('ward_'.$attendance, $day, $this->user));
        }

        return $changed;
    }
}
