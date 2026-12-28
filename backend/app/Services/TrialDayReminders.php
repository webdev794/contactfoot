<?php

namespace App\Services;

use App\Models\TrialDay;
use App\Models\TrialDayRegistration;
use App\Notifications\TrialDayNotice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Notification;

/**
 * Trial days part 2 (decisions.md 2026-12-28): the reminder bell the day before the event, sent by the scheduled command
 * trial-days:remind (cron `schedule:run` on the shared host; no long-running worker). Safe to run any number of times,
 * also two runs at once: each registration is claimed with one conditional UPDATE (reminder_sent_for = the event date)
 * before its bells go, so a registration is reminded once per event date. Only events still on the list (published,
 * free, verified club: TrialDay::publiclyVisible) whose date is tomorrow, and only registrations still "registered":
 * never a cancelled, hidden or removed event, never a withdrawn registration. The player and their consented guardians
 * (User::countingGuardians, a link that counts now) get the bell.
 */
class TrialDayReminders
{
    /** Sends the due reminders; returns how many registrations were reminded. */
    public static function send(): int
    {
        $date = today()->addDay()->toDateString();
        $sent = 0;
        TrialDay::publiclyVisible()->whereDate('event_date', $date)->with('club')->orderBy('id')
            ->each(function (TrialDay $day) use ($date, &$sent) {
                $due = fn () => TrialDayRegistration::where('trial_day_id', $day->id)->where('status', 'registered')
                    ->where(fn (Builder $q) => $q->whereNull('reminder_sent_for')->orWhereDate('reminder_sent_for', '!=', $date));
                foreach ($due()->with('user')->orderBy('id')->get() as $registration) {
                    // The claim: only one run (and only once) turns this registration's reminder to the event date.
                    $claimed = $due()->whereKey($registration->id)->update(['reminder_sent_for' => $date]);
                    if ($claimed !== 1 || ! $registration->user) {
                        continue;
                    }
                    $registration->user->notify(new TrialDayNotice('reminder', $day));
                    Notification::send($registration->user->countingGuardians()->get(), new TrialDayNotice('ward_reminder', $day, $registration->user));
                    $sent++;
                }
            });

        return $sent;
    }
}
