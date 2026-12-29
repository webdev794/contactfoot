<?php

namespace App\Services;

use App\Models\Scholarship;
use App\Models\ScholarshipApplication;
use App\Notifications\ScholarshipDeadlineNotice;
use Illuminate\Database\Eloquent\Builder;

/**
 * Scholarships follow-ups (decisions.md 2026-12-29): the bell reminder a week before a tracked scholarship's deadline, sent
 * by the scheduled command scholarships:remind (cron `schedule:run` on the shared host; no long-running worker), the same
 * pattern as TrialDayReminders. Only scholarships still on the list (Scholarship::publiclyVisible: published, not closed,
 * deadline today or later, a club's only while it is verified and declared free) whose deadline is within
 * Scholarship::BELL_DAYS days, and only tracker lines still "To prepare" (as the page's reminders): never a closed, hidden or
 * removed scholarship, never a line added by hand (no scholarship behind it). Safe to run any number of times, also two runs
 * at once: each line is claimed with one conditional UPDATE (reminder_sent_for = the deadline) before its bell, so a member
 * gets one bell per scholarship and deadline (also after removing the line and tracking it again); a deadline moved by the club gets one bell for the new date.
 */
class ScholarshipReminders
{
    /** Sends the due reminders; returns how many tracker lines were reminded. */
    public static function send(): int
    {
        $sent = 0;
        Scholarship::publiclyVisible()->whereDate('deadline', '<=', today()->addDays(Scholarship::BELL_DAYS))->orderBy('id')
            ->each(function (Scholarship $s) use (&$sent) {
                $deadline = $s->deadline->toDateString();
                $due = fn () => ScholarshipApplication::where('scholarship_id', $s->id)->where('status', 'to_prepare')
                    ->where(fn (Builder $q) => $q->whereNull('reminder_sent_for')->orWhereDate('reminder_sent_for', '!=', $deadline));
                foreach ($due()->with('user')->orderBy('id')->get() as $line) {
                    // The claim: only one run (and only once) turns this line's reminder to the deadline.
                    $claimed = $due()->whereKey($line->id)->update(['reminder_sent_for' => $deadline]);
                    if ($claimed !== 1 || ! $line->user) {
                        continue;
                    }
                    // A line removed and tracked again is a new line: the member already had this bell, none again.
                    if ($line->user->notifications()->where('type', ScholarshipDeadlineNotice::TYPE)
                        ->where('data->tracked_scholarship_id', $s->id)->where('data->params->date', $deadline)->exists()) {
                        continue;
                    }
                    $line->user->notify(new ScholarshipDeadlineNotice($s));
                    $sent++;
                }
            });

        return $sent;
    }
}
