<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;
use Illuminate\Support\Str;

/**
 * B117 (Claude safety default, 2026-12-21): while an offer or a trial day is hidden (or removed) after an "asks for
 * money" report, its club may not start or continue Messages conversations through it (applications / registrations
 * stay; the player's side and the club's other conversations are not affected).
 *
 * B119 (Claude's default, 2026-12-23; spec: "any offer reported for asking money is hidden pending review"; as B78 for
 * Community posts): a report holds it only while it is part of that review: not dismissed by an admin, and made since
 * an admin last put the item back on the board (putBack(): the reports made before were checked then). An admin hiding
 * or removing it with the reason "asks_for_money" holds it too. Hidden later for another reason (an admin check, the
 * club losing its verification), the club writes again and no "asks for money" reason is shown; a new money report
 * holds it again. For models with status hidden|removed, a reports() morph relation and the audit rows
 * "<model>.hidden", "<model>.removed" and "<model>.put_back" (offer.*, trial_day.*).
 */
trait HeldForMoneyReport
{
    public function isHeldForMoneyReport(): bool
    {
        if (! in_array($this->status, ['hidden', 'removed'], true)) {
            return false;
        }
        $prefix = Str::snake(class_basename($this));
        $log = AuditLog::where('target_type', $this->getMorphClass())->where('target_id', $this->getKey())
            ->whereIn('action', [$prefix.'.hidden', $prefix.'.removed', $prefix.'.put_back'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get(['action', 'meta', 'created_at']);

        // Hidden or removed by an admin for asking money (the report type given as the reason).
        $lastHidden = $log->first(fn (AuditLog $row) => $row->action !== $prefix.'.put_back');
        if (($lastHidden?->meta['reason'] ?? null) === 'asks_for_money') {
            return true;
        }

        // A report made in the same second as the put back still counts (the safe side).
        $putBackAt = $log->firstWhere('action', $prefix.'.put_back')?->created_at;

        return $this->reports()->where('type', 'asks_for_money')->where('status', '!=', 'dismissed')
            ->when($putBackAt, fn ($query) => $query->where('created_at', '>=', $putBackAt))
            ->exists();
    }
}
