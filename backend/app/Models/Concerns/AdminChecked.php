<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Administration part 1 (decisions.md 2026-12-23): a licence (agents, coaches) or a profile (photographers, sponsors) the
 * Contactfoot team checks. Three states, shown on the public pages: declared, not checked (no decision); checked by
 * Contactfoot (CHECKED_AT set, with who); not confirmed by Contactfoot (NOT_CONFIRMED_AT set: the team could not confirm
 * it). Each change writes audit_log ("<prefix>checked", "<prefix>not_confirmed", "<prefix>check_undone"); the reason and
 * the history are in admin_decisions (AdminChecks). A changed licence / name clears both states (clearCheckWhenChanged(),
 * called from the model's saving hook): what was checked is no longer what is shown.
 *
 * The model defines: CHECKED_AT, CHECKED_BY, NOT_CONFIRMED_AT (column names), CHECKED_FIELDS (fields whose change clears
 * the check) and AUDIT_PREFIX (e.g. "agent.licence_", "photographer.").
 */
trait AdminChecked
{
    /** 'checked' | 'not_confirmed' | 'declared' (no decision yet, or the licence / name changed since). */
    public function checkState(): string
    {
        return match (true) {
            $this->{static::CHECKED_AT} !== null => 'checked',
            $this->{static::NOT_CONFIRMED_AT} !== null => 'not_confirmed',
            default => 'declared',
        };
    }

    public function markCheckedBy(User $admin): void
    {
        self::requireCheckingAdmin($admin);
        $this->forceFill([static::CHECKED_AT => now(), static::CHECKED_BY => $admin->id, static::NOT_CONFIRMED_AT => null])->save();
        AuditLog::record($admin, static::AUDIT_PREFIX.'checked', $this);
    }

    public function markNotConfirmedBy(User $admin): void
    {
        self::requireCheckingAdmin($admin);
        $this->forceFill([static::CHECKED_AT => null, static::CHECKED_BY => null, static::NOT_CONFIRMED_AT => now()])->save();
        AuditLog::record($admin, static::AUDIT_PREFIX.'not_confirmed', $this);
    }

    /** Undo: back to "declared, not checked" (waiting for a decision again). */
    public function clearCheckBy(User $admin): void
    {
        self::requireCheckingAdmin($admin);
        $this->forceFill([static::CHECKED_AT => null, static::CHECKED_BY => null, static::NOT_CONFIRMED_AT => null])->save();
        AuditLog::record($admin, static::AUDIT_PREFIX.'check_undone', $this);
    }

    /** Saving hook: a new licence / name must be checked again (both "checked" and "not confirmed" go). */
    protected function clearCheckWhenChanged(): void
    {
        if ($this->exists && $this->isDirty(static::CHECKED_FIELDS)
            && ($this->{static::CHECKED_AT} !== null || $this->{static::NOT_CONFIRMED_AT} !== null)) {
            $this->{static::CHECKED_AT} = null;
            $this->{static::CHECKED_BY} = null;
            $this->{static::NOT_CONFIRMED_AT} = null;
        }
    }

    /**
     * Also after the save: a copy of the profile loaded before the team's decision (the member's form was open while an
     * admin checked it) does not know about the check, so the stored one is cleared here. Never "checked" on a licence or
     * name nobody checked.
     */
    public static function bootAdminChecked(): void
    {
        static::saved(function (self $model) {
            if ($model->wasChanged(static::CHECKED_FIELDS)) {
                static::query()->whereKey($model->getKey())
                    ->where(fn ($q) => $q->whereNotNull(static::CHECKED_AT)->orWhereNotNull(static::NOT_CONFIRMED_AT))
                    ->update([static::CHECKED_AT => null, static::CHECKED_BY => null, static::NOT_CONFIRMED_AT => null]);
            }
        });
    }

    private static function requireCheckingAdmin(User $admin): void
    {
        // A suspended admin account decides nothing (as the Administration page refuses it).
        if (! $admin->isActiveAdmin()) {
            throw new AuthorizationException('Only admins check licences and profiles.');
        }
    }
}
