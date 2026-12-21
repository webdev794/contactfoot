<?php

namespace App\Models\Concerns;

/**
 * B117 (Claude safety default, 2026-12-21): while an offer or a trial day is hidden (or removed) after an "asks for
 * money" report, its club may not start or continue Messages conversations through it (applications / registrations
 * stay; the player's side and the club's other conversations are not affected). An admin putting it back on the
 * board (status published again) lifts it. For models with status hidden|removed and a reports() morph relation.
 */
trait HeldForMoneyReport
{
    public function isHeldForMoneyReport(): bool
    {
        return in_array($this->status, ['hidden', 'removed'], true)
            && $this->reports()->where('type', 'asks_for_money')->exists();
    }
}
