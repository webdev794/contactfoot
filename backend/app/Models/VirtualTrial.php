<?php

namespace App\Models;

use App\Exceptions\TrialActionRefused;
use App\Models\Concerns\HeldForMoneyReport;
use App\Models\Concerns\ValidatesCodes;
use App\Services\Codes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Validation\ValidationException;

/**
 * A virtual trial (myspace_virtualtrials.png): a club or academy asks for 2 to 6 filmed drills
 * (codes in packages/shared/src/codes/drills.json) and players answer with their own videos.
 * status: published | closed (by the club) | hidden (pending review) | removed (by an admin).
 *
 * Same safety rules as offers: only a verified club publishes, the club declares the trial free, and a
 * deadline is required (checked on every Eloquent save). Every list shown to players must use
 * scopePubliclyVisible(), which re-checks them at read time (a club that loses its verification
 * disappears at once). NEVER mass-update virtual_trials.status: change it one by one through close(), hide(),
 * hideBySystem(), remove(), putBack() and restoreBy() (they write audit_log).
 *
 * Reports and moderation (decisions.md 2026-12-31 "Virtual trials: report and moderation"): anyone signed in reports
 * the club's trial (not a player's sent trial: Messages reports cover those conversations); "asks for money" hides it
 * pending review (Report::created) and holds the club's Messages through it (B117, HeldForMoneyReport); the team puts
 * it back or removes it on Administration › Reports (AdminReports). Trials players already sent stay with the club.
 */
class VirtualTrial extends Model
{
    use HeldForMoneyReport, ValidatesCodes;

    public const MIN_DRILLS = 2;

    public const MAX_DRILLS = 6;

    protected $fillable = ['club_id', 'created_by', 'title', 'position', 'country', 'age_min', 'age_max', 'drills', 'deadline', 'free_trial_declared'];

    protected array $codeFields = [
        'position' => 'positions',
        'country' => 'countries',
        'drills' => 'drills',
        'status' => 'virtual_trial_statuses',
    ];

    protected $attributes = ['status' => 'published', 'free_trial_declared' => false];

    protected function casts(): array
    {
        return [
            'drills' => 'array',
            'deadline' => 'date',
            'published_at' => 'datetime',
            'free_trial_declared' => 'boolean',
            'age_min' => 'integer',
            'age_max' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (VirtualTrial $trial) {
            $drills = (array) $trial->drills;
            if (count($drills) < self::MIN_DRILLS || count($drills) > self::MAX_DRILLS || count(array_unique($drills)) !== count($drills)) {
                throw ValidationException::withMessages(['drills' => 'A virtual trial has 2 to 6 different drills.']);
            }
            if ($trial->position !== null && ! in_array($trial->position, Codes::positionsFor('player'), true)) {
                throw ValidationException::withMessages(['position' => 'A virtual trial is for a player position.']);
            }
            if ($trial->age_min !== null && $trial->age_max !== null && $trial->age_min > $trial->age_max) {
                throw ValidationException::withMessages(['age_max' => 'age_max must be at least age_min.']);
            }
            if ($trial->status === 'published' && $trial->isDirty(['status', 'free_trial_declared', 'deadline', 'club_id'])) {
                if ($reason = $trial->publishBlockReason()) {
                    throw new TrialActionRefused($reason);
                }
                $trial->published_at ??= now();
            }
        });
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(VirtualTrialSubmission::class);
    }

    public function reports(): MorphMany
    {
        return $this->morphMany(Report::class, 'reportable');
    }

    /** Same rules and codes as Offer::publishBlockReason(). */
    public function publishBlockReason(): ?string
    {
        $club = Club::find($this->club_id);
        if (! $club?->isVerified()) {
            return 'club_not_verified';
        }
        if (! $this->free_trial_declared) {
            return 'free_trial_not_declared';
        }
        if ($this->deadline === null) {
            return 'deadline_missing';
        }
        if ($this->deadline->lt(today())) {
            return 'deadline_passed';
        }

        return null;
    }

    /**
     * The club stops taking videos (videos already sent stay for review). Only a trial on the list: one hidden or removed
     * by Contactfoot stays as the team left it. @throws TrialActionRefused not_published
     */
    public function close(): void
    {
        if ($this->status !== 'published') {
            throw new TrialActionRefused('not_published');
        }
        $this->forceFill(['status' => 'closed'])->save();
    }

    // ---- Moderation (Administration › Reports) ------------------------------

    /** Admin hides the trial pending review. */
    public function hide(User $admin, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        $this->forceFill(['status' => 'hidden'])->save();
        AuditLog::record($admin, 'virtual_trial.hidden', $this, array_filter(['reason' => $reason]));
    }

    /** Automatic hide by the system (reported for asking money); audit row has no actor. */
    public function hideBySystem(string $reason): void
    {
        $this->forceFill(['status' => 'hidden'])->save();
        AuditLog::record(null, 'virtual_trial.hidden', $this, ['reason' => $reason, 'by' => 'system']);
    }

    /** The Contactfoot team removes the trial: it leaves the list for good; trials already sent stay with the club. */
    public function remove(User $admin, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        $this->forceFill(['status' => 'removed'])->save();
        AuditLog::record($admin, 'virtual_trial.removed', $this, array_filter(['reason' => $reason]));
    }

    /**
     * An admin checked the hidden (or removed) trial and puts it back on the list; the publishing rules are checked again
     * (the saving hook). "Asks for money" reports made before no longer hold its club's messages (B119).
     *
     * @throws TrialActionRefused not_hidden, or publishBlockReason()'s codes
     */
    public function putBack(User $admin): void
    {
        self::requireAdmin($admin);
        if (! in_array($this->status, ['hidden', 'removed'], true)) {
            throw new TrialActionRefused('not_hidden');
        }
        $from = $this->status;
        $this->forceFill(['status' => 'published'])->save();
        AuditLog::record($admin, 'virtual_trial.put_back', $this, ['from' => $from]);
    }

    /**
     * Undo of a team decision (Administration › Reports, as B240): the trial goes back to the status it had before the
     * decision: hidden / removed through hide() / remove() with the reason it had then (asks_for_money keeps its club's
     * messages held); published through putBack() (the publishing rules again); closed as the club left it.
     *
     * @throws TrialActionRefused when the publishing rules refuse it now (back to published)
     */
    public function restoreBy(User $admin, string $status, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        match ($status) {
            'hidden' => $this->hide($admin, $reason),
            'removed' => $this->remove($admin, $reason),
            'published' => $this->putBack($admin),
            'closed' => $this->restoreClosed($admin),
        };
    }

    private function restoreClosed(User $admin): void
    {
        $from = $this->status;
        $this->forceFill(['status' => 'closed'])->save();
        AuditLog::record($admin, 'virtual_trial.restored', $this, ['from' => $from, 'to' => 'closed']);
    }

    /** Moderation: an admin account that is not suspended (B151). */
    private static function requireAdmin(User $user): void
    {
        if (! $user->isActiveAdmin()) {
            throw new AuthorizationException('Only admins moderate virtual trials.');
        }
    }

    /** Open to players: published, free, verified club, deadline today or later (re-checked). */
    public function isOpen(): bool
    {
        return $this->status === 'published'
            && $this->free_trial_declared
            && $this->deadline !== null && $this->deadline->gte(today())
            && Club::whereKey($this->club_id)->where('verification_status', 'verified')->exists();
    }

    /** Use for EVERY list shown to players or guests. */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('status', 'published')
            ->where('free_trial_declared', true)
            ->whereDate('deadline', '>=', today())
            ->whereHas('club', fn (Builder $q) => $q->where('verification_status', 'verified'));
    }
}
