<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\TrialDay;
use Illuminate\Database\Eloquent\Builder;

/**
 * Administration (/admin): what every tab of the moderation console shares (part 1, decisions.md 2026-12-23). The tabs
 * are separate pages (admin/verifications, admin/accounts; later parts add theirs) with the same frame: the hero, the
 * three counters and the tab bar (resources/js/components/admin/admin-shell.tsx). The counters are read-only counts of
 * existing data:
 * - open reports: reports not handled yet (open or in progress), as on the admin's Home;
 * - verifications waiting: clubs, licences and profiles waiting for a decision (AdminChecks);
 * - suspicious offers: offers and trial days with a report not handled yet (hidden or not), handled on the Reports tab.
 * Part 2a (decisions.md 2026-12-24): the counters link to the tab where they are handled, and `waiting` gives the tabs'
 * badges: cases on the Reports tab (AdminReports) and guardian links on hold (AdminGuardians). Part 2b adds the sponsor
 * texts waiting for review (AdminSponsorTexts) and the News and Scores editors (no badge: nothing waits there). Part 3b:
 * contract statuses waiting for the team (AdminContracts) and requests nobody answered (AdminRequests).
 */
final class AdminConsole
{
    /** @return array{open_reports: int, verifications: int, suspicious_offers: int} */
    public static function counters(): array
    {
        $open = fn (Builder $q) => $q->whereIn('status', ['open', 'reviewing']);

        return [
            'open_reports' => OfferBoard::adminCounters()['open_reports'],
            'verifications' => AdminChecks::waitingTotal(),
            'suspicious_offers' => Offer::whereHas('reports', $open)->count() + TrialDay::whereHas('reports', $open)->count(),
        ];
    }

    /** Props of the console's frame, for every tab. @return array<string, mixed> */
    public static function frame(): array
    {
        return [
            'stats' => OfferBoard::heroStats(),
            'counters' => self::counters(),
            'waiting' => ['reports' => AdminReports::caseCount(), 'guardians' => AdminGuardians::heldCount(), 'sponsor_texts' => AdminSponsorTexts::waitingCount(),
                'contracts' => AdminContracts::waitingCount(), 'requests' => AdminRequests::waitingCount()],
            // Admin two-factor sign-in (decisions.md 2026-12-30): whether it is required, and whether the admin viewing has none
            // (the notice above the tabs).
            'twoFactor' => AdminTwoFactors::frameNotice(auth()->user()),
        ];
    }
}
