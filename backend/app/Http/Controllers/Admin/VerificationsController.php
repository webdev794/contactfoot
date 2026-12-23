<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminDecision;
use App\Services\AdminChecks;
use App\Services\AdminConsole;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration › Verifications (/admin, the console's first tab; admin accounts only: routes/web.php). Clubs and
 * academies waiting for verification, licences of agents and coaches, photographer and sponsor profiles: each waiting
 * item with its facts (emails included: admin only) and the decision buttons, and the latest decisions with Undo.
 * Decisions go through AdminChecks (model methods with audit_log, admin_decisions, the member's bell). Errors are
 * translation keys (admin.errors.*).
 */
class VerificationsController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('admin/verifications', [
            ...AdminConsole::frame(),
            'sections' => collect(array_keys(AdminChecks::KINDS))->mapWithKeys(fn (string $kind) => [$kind => AdminChecks::section($kind)])->all(),
            'options' => [
                'maxReason' => AdminDecision::MAX_REASON,
                'minReason' => AdminDecision::MIN_REASON,
                'maxWaiting' => AdminChecks::MAX_WAITING,
                'maxDecided' => AdminChecks::MAX_DECIDED,
            ],
        ]);
    }

    /**
     * A decision on one item: the page sends what it showed (state and version), so a decision never applies to a club,
     * licence or profile that changed meanwhile. An unknown id, or a profile of another account type: 404.
     */
    public function decide(Request $request, string $kind, string $id): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in($kind === 'club' ? AdminChecks::CLUB_DECISIONS : AdminChecks::CHECK_DECISIONS)],
            'state' => ['required', 'string', 'max:20'],
            'version' => ['required', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ], [
            'decision.*' => 'admin.errors.invalid',
            'state.*' => 'admin.errors.changed',
            'version.*' => 'admin.errors.changed',
            'reason.*' => 'admin.errors.reason',
        ]);
        $subject = AdminChecks::find($kind, (int) $id);
        abort_if($subject === null, 404);

        // A refusal or "not confirmed" says why (shown to the member or the club's staff); other decisions keep no text.
        $needsReason = in_array($data['decision'], ['refuse', 'not_confirmed'], true);
        $reason = TypedText::clean($data['reason'] ?? null);
        if ($needsReason && (mb_strlen($reason) < AdminDecision::MIN_REASON || mb_strlen($reason) > AdminDecision::MAX_REASON)) {
            throw ValidationException::withMessages(['reason' => 'admin.errors.reason']);
        }

        AdminChecks::decide($request->user(), $kind, $subject, $data['decision'], $needsReason ? $reason : null, $data['state'], $data['version']);

        return back();
    }
}
