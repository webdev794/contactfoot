<?php

namespace App\Models;

use App\Exceptions\TrialDayRefused;
use App\Models\Concerns\HeldForMoneyReport;
use App\Models\Concerns\ValidatesCodes;
use App\Notifications\TrialDayNotice;
use App\Services\Codes;
use App\Services\ScamSignals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Football › Trial days (football_trialdays.png): an in-person trial event posted by a verified club or academy.
 * status: published | cancelled (by the club) | hidden (pending review) | removed (by an admin).
 *
 * Same safety rules as offers (spec: "verified events; paid 'guaranteed' events blocked"): only a verified club
 * publishes, the club declares the event free for players, and its texts may not ask for money, promise a contract or
 * visa, or give an outside contact (ScamSignals; checked on every Eloquent save while published). A trial day reported
 * for asking money is hidden at once pending review (Report::created). Every list shown to players or guests must use
 * scopePubliclyVisible(), which re-checks the rules at read time. NEVER mass-update trial_days.status: change it one
 * by one through post(), cancelByClub(), hide(), hideBySystem(), remove() and putBack() (they write audit_log). The club
 * edits its own event through editByClub() (part 2, decisions.md 2026-12-28).
 */
class TrialDay extends Model
{
    use HeldForMoneyReport, ValidatesCodes;

    public const MAX_TITLE = 120;

    public const MAX_CITY = 80;

    public const MAX_VENUE = 160;

    public const MAX_DESCRIPTION = 2000;

    public const MIN_CAPACITY = 1;

    public const MAX_CAPACITY = 500;

    /** Part 2: what the organising club may change after posting (editByClub). */
    public const EDITABLE = ['title', 'city', 'country', 'venue', 'event_date', 'start_time', 'capacity', 'description'];

    /** A change of one of these (date, time or place) tells the registered players and their guardians (bell). */
    public const CHANGE_FIELDS = ['event_date', 'start_time', 'city', 'country', 'venue'];

    /** ScamSignals flags that block a trial day's texts: payment, "guaranteed" visa or contract. */
    public const BLOCKED_FLAGS = ['asks_for_money' => 'asks_for_money', 'guaranteed_visa' => 'guarantee', 'guaranteed_contract' => 'guarantee'];

    protected $fillable = [
        'club_id', 'title', 'city', 'country', 'venue', 'event_date', 'start_time', 'position', 'age_min', 'age_max',
        'capacity', 'description', 'free_trial_declared',
        // Football › Women's football: a women's football trial day (shown with a tag and on /womens-football).
        'is_womens',
    ];

    protected array $codeFields = [
        'position' => 'positions',
        'country' => 'countries',
        'status' => 'trial_day_statuses',
    ];

    protected $attributes = ['status' => 'published', 'free_trial_declared' => false, 'is_example' => false, 'is_womens' => false];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'published_at' => 'datetime',
            'free_trial_declared' => 'boolean',
            'is_example' => 'boolean',
            'is_womens' => 'boolean',
            'age_min' => 'integer',
            'age_max' => 'integer',
            'capacity' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (TrialDay $day) {
            if ($day->position !== null && ! in_array($day->position, Codes::positionsFor('player'), true)) {
                throw ValidationException::withMessages(['position' => 'A trial day is for a player position.']);
            }
            if ($day->age_min !== null && $day->age_max !== null && $day->age_min > $day->age_max) {
                throw ValidationException::withMessages(['age_max' => 'age_max must be at least age_min.']);
            }
            if ($day->capacity < self::MIN_CAPACITY || $day->capacity > self::MAX_CAPACITY) {
                throw ValidationException::withMessages(['capacity' => 'Capacity must be between 1 and 500.']);
            }
            if ($day->start_time !== null && ! preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $day->start_time)) {
                throw ValidationException::withMessages(['start_time' => 'start_time is HH:MM.']);
            }
            if ($day->status === 'published' && $day->isDirty(['status', 'free_trial_declared', 'event_date', 'club_id', 'title', 'city', 'venue', 'description'])) {
                if ($reason = $day->publishBlockReason()) {
                    throw new TrialDayRefused($reason);
                }
                $day->published_at ??= now();
            }
        });
        // Trial days: attendance (decisions.md 2026-12-30): checks made at the event count only while it is published.
        static::saved(function (TrialDay $day) {
            if ($day->wasChanged('status')) {
                TrialDayCareerCheck::refreshForTrialDays([$day->id]);
            }
        });
    }

    // ---- Relations -------------------------------------------------------

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(TrialDayRegistration::class);
    }

    public function reports(): MorphMany
    {
        return $this->morphMany(Report::class, 'reportable');
    }

    // ---- Rules -----------------------------------------------------------

    /**
     * Why this trial day cannot be published, or null. Codes: club_not_verified, free_trial_not_declared, date_missing,
     * date_passed, then textBlockReason()'s codes.
     */
    public function publishBlockReason(): ?string
    {
        $club = Club::find($this->club_id); // fresh: verification may have just changed
        if (! $club?->isVerified()) {
            return 'club_not_verified';
        }
        if (! $this->free_trial_declared) {
            return 'free_trial_not_declared';
        }
        if ($this->event_date === null) {
            return 'date_missing';
        }
        // Open until the end of the event day (same rule as an offer's deadline).
        if ($this->event_date->lt(today())) {
            return 'date_passed';
        }

        // B114: the city is free text too (shown in the list's heading), so it is checked like the others.
        return self::textBlockReason([$this->title, $this->city, $this->venue, $this->description]);
    }

    /**
     * The rule-based checker on the event's texts (not AI, not a guarantee): asking for money (fees, "registration",
     * payment), a "guaranteed" contract or visa, or an outside contact (phone, email, link, app handle: players reach
     * the club through Messages). Codes: asks_for_money, guarantee, outside_contact.
     *
     * @param  list<string|null>  $texts
     */
    public static function textBlockReason(array $texts): ?string
    {
        foreach ($texts as $text) {
            if (blank($text)) {
                continue;
            }
            $check = ScamSignals::check((string) $text);
            foreach (self::BLOCKED_FLAGS as $flag => $reason) {
                if (in_array($flag, $check['flags'], true)) {
                    return $reason;
                }
            }
            if ($check['outsideContact'] || in_array('private_contact', $check['flags'], true)) {
                return 'outside_contact';
            }
        }

        return null;
    }

    /** Open for registration: published, free, verified club, event today or later (re-checked). */
    public function isOpen(): bool
    {
        return $this->status === 'published'
            && $this->free_trial_declared
            && $this->event_date !== null && $this->event_date->gte(today())
            && Club::whereKey($this->club_id)->where('verification_status', 'verified')->exists();
    }

    public function isPubliclyVisible(): bool
    {
        return $this->isOpen();
    }

    public function registeredCount(): int
    {
        return $this->registrations()->where('status', 'registered')->count();
    }

    public function spotsLeft(): int
    {
        return max(0, $this->capacity - $this->registeredCount());
    }

    /** Use for EVERY list shown to players or guests. */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('status', 'published')
            ->where('free_trial_declared', true)
            ->whereDate('event_date', '>=', today())
            ->whereHas('club', fn (Builder $q) => $q->where('verification_status', 'verified'));
    }

    // ---- Club actions ----------------------------------------------------

    /**
     * A member of a verified club or academy posts a trial day (published at once, audit_log "trial_day.published").
     *
     * @param  array<string, mixed>  $data  validated fields (see $fillable)
     *
     * @throws TrialDayRefused
     */
    public static function post(User $member, array $data): self
    {
        $club = Club::find($data['club_id'] ?? null);
        if (! $club || $member->isSuspended() || ! $member->isClub() || ! $member->isMemberOf($club)) {
            throw new TrialDayRefused('not_a_member');
        }
        $day = new self($data);
        $day->created_by = $member->id;
        $day->status = 'published';
        $day->save(); // the saving hook checks the publishing rules
        AuditLog::record($member, 'trial_day.published', $day, ['by' => 'club']);

        return $day;
    }

    /**
     * Why the club can't edit this event now, or null. Codes: edit_cancelled (cancelled by the club), edit_review (hidden
     * pending review or removed by the team: Administration decides), edit_past (the event day is over),
     * club_not_verified (the same rule as posting).
     */
    public function editBlockReason(): ?string
    {
        return match (true) {
            $this->status === 'cancelled' => 'edit_cancelled',
            $this->status !== 'published' => 'edit_review',
            $this->event_date === null || $this->event_date->lt(today()) => 'edit_past',
            ! Club::find($this->club_id)?->isVerified() => 'club_not_verified',
            default => null,
        };
    }

    /**
     * Trial days part 2: a member of the organising club edits the event (EDITABLE fields only: the club, position, ages,
     * women's tag and the free declaration stay as posted). The publishing rules run again on save (texts, date); the
     * number of places never goes under the players already registered (counted under the same lock as register()).
     * When the date, time or place changes (CHANGE_FIELDS), the registered players and their consented guardians get a
     * bell. audit_log "trial_day.edited" with the changed fields.
     *
     * @param  array<string, mixed>  $data  validated and cleaned fields
     * @return list<string> the changed fields (empty: nothing changed, nothing written)
     *
     * @throws AuthorizationException not a (non-suspended) member of the organising club
     * @throws TrialDayRefused editBlockReason()'s codes, capacity_below_registered, publishBlockReason()'s codes
     */
    public function editByClub(User $member, array $data): array
    {
        if ($member->isSuspended() || ! $member->isClub() || ! $member->isMemberOf($this->club_id)) {
            throw new AuthorizationException('Only the club\'s members manage its trial days.');
        }
        $changed = DB::transaction(function () use ($data) {
            // Same lock as TrialDayRegistration::register(): the places are counted while no one registers.
            DB::table('trial_days')->where('id', $this->id)->update(['capacity' => DB::raw('capacity')]);
            $this->refresh();
            if ($reason = $this->editBlockReason()) {
                throw new TrialDayRefused($reason);
            }
            $this->fill(Arr::only($data, self::EDITABLE));
            if ($this->isDirty('capacity') && $this->capacity < $this->registeredCount()) {
                throw new TrialDayRefused('capacity_below_registered');
            }
            $fields = array_keys($this->getDirty());
            if ($fields) {
                $this->save(); // the saving hook checks the publishing rules again
            }

            return $fields;
        });
        if ($changed) {
            AuditLog::record($member, 'trial_day.edited', $this, ['by' => 'club', 'fields' => $changed]);
        }
        if (array_intersect($changed, self::CHANGE_FIELDS)) {
            $this->notifyRegistered('changed');
        }

        return $changed;
    }

    /** The club cancels the event: registered players and their guardians get a bell. */
    public function cancelByClub(User $member): void
    {
        if ($member->isSuspended() || ! $member->isMemberOf($this->club_id)) {
            throw new AuthorizationException('Only the club\'s members manage its trial days.');
        }
        if ($this->status !== 'published') {
            throw new TrialDayRefused('not_published');
        }
        $this->forceFill(['status' => 'cancelled'])->save();
        AuditLog::record($member, 'trial_day.cancelled', $this, ['by' => 'club']);
        $this->notifyRegistered('cancelled');
    }

    /** Admin hides the trial day pending review. */
    public function hide(User $admin, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        $this->forceFill(['status' => 'hidden'])->save();
        AuditLog::record($admin, 'trial_day.hidden', $this, array_filter(['reason' => $reason]));
    }

    /** Automatic hide by the system (reported for asking money); audit row has no actor. */
    public function hideBySystem(string $reason): void
    {
        $this->forceFill(['status' => 'hidden'])->save();
        AuditLog::record(null, 'trial_day.hidden', $this, ['reason' => $reason, 'by' => 'system']);
    }

    /**
     * The Contactfoot team removes the trial day (Administration › Reports). Part 2b: the registered players and their
     * consented guardians get a bell that Contactfoot removed it, without the reason (TrialDayNotice removed).
     */
    public function remove(User $admin, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        $from = $this->status;
        $this->forceFill(['status' => 'removed'])->save();
        AuditLog::record($admin, 'trial_day.removed', $this, array_filter(['reason' => $reason]));
        if ($from !== 'removed') {
            $this->notifyRegistered('removed');
        }
    }

    /**
     * An admin checked the hidden (or removed) trial day and puts it back on the list; the publishing rules are checked
     * again. "Asks for money" reports made before no longer hold its club's messages (B119, isHeldForMoneyReport()).
     * A removed event back on the list: the registered players told it was removed (and their guardians) get a bell (B240).
     *
     * @throws TrialDayRefused not_hidden, or publishBlockReason()'s codes
     */
    public function putBack(User $admin): void
    {
        self::requireAdmin($admin);
        if (! in_array($this->status, ['hidden', 'removed'], true)) {
            throw new TrialDayRefused('not_hidden');
        }
        $from = $this->status;
        $this->forceFill(['status' => 'published'])->save();
        AuditLog::record($admin, 'trial_day.put_back', $this, ['from' => $from]);
        if ($from === 'removed') {
            $this->notifyRegistered('back');
        }
    }

    /**
     * Undo of a team decision (Administration › Reports, B240): the event goes back to the status it had before the
     * decision. hidden / removed: through hide() / remove() with the reason it had then ($reason: asks_for_money keeps its
     * club's messages held, B119); published: through putBack() (the publishing rules again); cancelled: as the club left
     * it (registrations untouched, no bell to the players). The caller tells the club's staff.
     *
     * @throws TrialDayRefused when the publishing rules refuse it now (back to published)
     */
    public function restoreBy(User $admin, string $status, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        match ($status) {
            'hidden' => $this->hide($admin, $reason),
            'removed' => $this->remove($admin, $reason),
            'published' => $this->putBack($admin),
            'cancelled' => $this->restoreCancelled($admin),
        };
    }

    private function restoreCancelled(User $admin): void
    {
        $from = $this->status;
        $this->forceFill(['status' => 'cancelled'])->save();
        AuditLog::record($admin, 'trial_day.restored', $this, ['from' => $from, 'to' => 'cancelled']);
    }

    /** Moderation (Administration › Reports): an admin account that is not suspended (B151). */
    private static function requireAdmin(User $user): void
    {
        if (! $user->isActiveAdmin()) {
            throw new AuthorizationException('Only admins moderate trial days.');
        }
    }

    /** Bell to every registered player and their consented guardians. */
    private function notifyRegistered(string $kind): void
    {
        $this->registrations()->where('status', 'registered')->with('user')->get()->each(function (TrialDayRegistration $r) use ($kind) {
            if ($r->user) {
                $r->user->notify(new TrialDayNotice($kind, $this));
                Notification::send($r->user->countingGuardians()->get(), new TrialDayNotice('ward_'.$kind, $this, $r->user));
            }
        });
    }
}
