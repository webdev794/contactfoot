<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminDecision;
use App\Services\AdminConsole;
use App\Services\AdminReports;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration › Reports (/admin/reports; admin accounts only: routes/web.php). One queue of the open reports, newest
 * first, filtered by type (?type=protect|offers|virtual_trials|scholarships|profiles|community|conversations|guardian),
 * with the decisions and the latest ones with Undo; the Profiles filter also lists the profiles the team hid (to show
 * them again). Everything goes through AdminReports (model methods with audit_log, admin_decisions, bells). Errors are
 * translation keys (admin.errors.*, admin.reports.errors.*).
 */
class ReportsController extends Controller
{
    public function show(Request $request): Response
    {
        $type = $request->query('type');
        $filter = is_string($type) && array_key_exists($type, AdminReports::FILTERS) ? $type : 'all';

        return Inertia::render('admin/reports', [
            ...AdminConsole::frame(),
            'filter' => $filter,
            ...AdminReports::queue($filter),
            'decided' => AdminReports::decided(),
            // "Report this profile" (decisions.md 2026-12-31): profiles hidden by the team without an open report.
            'hiddenProfiles' => $filter === 'profiles' ? AdminReports::hiddenProfiles() : null,
            'options' => [
                'maxReason' => AdminDecision::MAX_REASON,
                'minReason' => AdminDecision::MIN_REASON,
                'maxCases' => AdminReports::MAX_CASES,
                'maxReports' => AdminReports::MAX_REPORTS,
                'maxDecided' => AdminReports::MAX_DECIDED,
            ],
        ]);
    }

    /**
     * A decision on one case: the page sends the version it showed, so a decision never applies to a case that changed
     * meanwhile. Every decision but "In progress" needs a reason; a warning or suspension names the account.
     */
    public function decide(Request $request, string $kind, string $id): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(AdminReports::DECISIONS)],
            'version' => ['required', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'account' => ['nullable', 'integer'],
        ], [
            'decision.*' => 'admin.errors.invalid',
            'version.*' => 'admin.errors.changed',
            'reason.*' => 'admin.errors.reason',
            'account.*' => 'admin.errors.invalid',
        ]);
        $needsReason = $data['decision'] !== 'in_progress';
        $reason = TypedText::clean($data['reason'] ?? null);
        if ($needsReason && (mb_strlen($reason) < AdminDecision::MIN_REASON || mb_strlen($reason) > AdminDecision::MAX_REASON)) {
            throw ValidationException::withMessages(['reason' => 'admin.errors.reason']);
        }

        AdminReports::decide($request->user(), $kind, (int) $id, $data['decision'], $needsReason ? $reason : null, $data['version'],
            isset($data['account']) ? (int) $data['account'] : null);

        return back();
    }

    /** Undo of a decision listed under the queue (refused with admin.errors.changed when no longer possible). */
    public function undo(Request $request, string $decision): RedirectResponse
    {
        AdminReports::undo($request->user(), (int) $decision);

        return back();
    }
}
