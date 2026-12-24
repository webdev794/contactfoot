<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminDecision;
use App\Services\AdminConsole;
use App\Services\AdminContracts;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration › Contract status (/admin/contracts; admin accounts only: routes/web.php): the contract statuses of Data ›
 * Free agents that no club on Contactfoot can confirm (the player's club is not on Contactfoot, or two verified clubs
 * share its name). The team confirms, or rejects with a reason the player reads; Undo of a player's latest decision.
 * Everything goes through AdminContracts. Errors are translation keys (admin.errors.*).
 */
class ContractsController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('admin/contracts', [
            ...AdminConsole::frame(),
            'contracts' => AdminContracts::list(),
            'decided' => AdminContracts::decided(),
            'options' => [
                'maxReason' => AdminDecision::MAX_REASON,
                'minReason' => AdminDecision::MIN_REASON,
                'maxRows' => AdminContracts::MAX_ROWS,
                'maxDecided' => AdminContracts::MAX_DECIDED,
            ],
        ]);
    }

    /** Confirm (no reason) or reject (a reason of 3 to 300 characters, shown to the player). */
    public function decide(Request $request, string $player): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(AdminContracts::DECISIONS)],
            'version' => ['required', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ], [
            'decision.*' => 'admin.errors.invalid',
            'version.*' => 'admin.errors.changed',
            'reason.*' => 'admin.errors.reason',
        ]);
        $reason = null;
        if ($data['decision'] === 'reject') {
            $reason = TypedText::clean($data['reason'] ?? '');
            if (mb_strlen($reason) < AdminDecision::MIN_REASON || mb_strlen($reason) > AdminDecision::MAX_REASON) {
                throw ValidationException::withMessages(['reason' => 'admin.errors.reason']);
            }
        }

        AdminContracts::decide($request->user(), (int) $player, $data['decision'], $reason, $data['version']);

        return back();
    }

    public function undo(Request $request, string $decision): RedirectResponse
    {
        AdminContracts::undo($request->user(), (int) $decision);

        return back();
    }
}
