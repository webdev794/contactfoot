<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminDecision;
use App\Services\AdminConsole;
use App\Services\AdminGuardians;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration › Guardian links (/admin/guardians; admin accounts only: routes/web.php). Parent or guardian links on
 * hold with the reports behind them: Release (the link counts again) or End link, each with a reason kept for the team;
 * the latest decisions with Undo (a release only). Everything goes through AdminGuardians (Guardian model methods with
 * audit_log, admin_decisions, the usual guardian bells). Errors are translation keys (admin.errors.*).
 */
class GuardiansController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('admin/guardians', [
            ...AdminConsole::frame(),
            'held' => AdminGuardians::held(),
            'decided' => AdminGuardians::decided(),
            'options' => [
                'maxReason' => AdminDecision::MAX_REASON,
                'minReason' => AdminDecision::MIN_REASON,
                'maxHeld' => AdminGuardians::MAX_HELD,
                'maxDecided' => AdminGuardians::MAX_DECIDED,
            ],
        ]);
    }

    /** Release or end a link on hold: the page sends the version it showed; a reason is always needed (team only). */
    public function decide(Request $request, string $link): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(AdminGuardians::DECISIONS)],
            'version' => ['required', 'string', 'max:40'],
            'reason' => ['required', 'string', 'max:2000'],
        ], [
            'decision.*' => 'admin.errors.invalid',
            'version.*' => 'admin.errors.changed',
            'reason.*' => 'admin.errors.reason',
        ]);
        $reason = TypedText::clean($data['reason']);
        if (mb_strlen($reason) < AdminDecision::MIN_REASON || mb_strlen($reason) > AdminDecision::MAX_REASON) {
            throw ValidationException::withMessages(['reason' => 'admin.errors.reason']);
        }

        AdminGuardians::decide($request->user(), (int) $link, $data['decision'], $reason, $data['version']);

        return back();
    }

    /** Undo of a release (refused with admin.errors.changed when no longer possible). */
    public function undo(Request $request, string $decision): RedirectResponse
    {
        AdminGuardians::undo($request->user(), (int) $decision);

        return back();
    }
}
