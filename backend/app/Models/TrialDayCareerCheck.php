<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trial days: attendance (decisions.md 2026-12-30). The organising club checked, at its trial day, a career entry of a
 * player it marked present (TrialDayAttendance::check). One row per registration and entry, on the exact version of the
 * entry the club saw. It makes the entry "Checked at a trial day" while it counts(): not undone by the team, the entry
 * unchanged, the player still marked present, the event still published and its club verified. An undone row stays (the
 * club can't check that version again at that event); a change of the entry deletes the rows (CareerEntry).
 */
class TrialDayCareerCheck extends Model
{
    protected $fillable = ['trial_day_registration_id', 'career_entry_id', 'entry_version', 'checked_by', 'checked_at'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime', 'undone_at' => 'datetime'];
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(TrialDayRegistration::class, 'trial_day_registration_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(CareerEntry::class, 'career_entry_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    /** Whether the check makes the entry "Checked at a trial day" now (see the class comment). */
    public function counts(CareerEntry $entry): bool
    {
        $registration = $this->registration;
        $day = $registration?->trialDay;

        return $this->undone_at === null
            && $this->career_entry_id === $entry->id
            && hash_equals($entry->factsVersion(), $this->entry_version)
            && $registration->status === 'registered'
            && $registration->attendance === TrialDayRegistration::PRESENT
            && $day?->status === 'published'
            && (bool) $day->club?->isVerified();
    }

    /** Levels of the entries checked at the given events (a club or event change can make the checks count or not). */
    public static function refreshForTrialDays(array $trialDayIds): void
    {
        if ($trialDayIds === []) {
            return;
        }
        $entryIds = self::whereIn('trial_day_registration_id', TrialDayRegistration::whereIn('trial_day_id', $trialDayIds)->select('id'))
            ->pluck('career_entry_id')->unique();
        foreach (CareerEntry::whereIn('id', $entryIds)->get() as $entry) {
            $entry->refreshVerificationLevel();
        }
    }
}
