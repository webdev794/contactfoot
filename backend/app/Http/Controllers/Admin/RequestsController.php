<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminDecision;
use App\Services\AdminConsole;
use App\Services\AdminRequests;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration › Requests (/admin/requests; admin accounts only: routes/web.php): plan, gift, Photographer Pro and
 * sponsor pack requests, newest first, filtered by type and status; the team marks one contacted or closed with a note for the team,
 * and can undo a request's latest decision. Everything goes through AdminRequests. Errors are translation keys
 * (admin.errors.*).
 */
class RequestsController extends Controller
{
    public function show(Request $request): Response
    {
        $type = in_array($request->query('type'), AdminRequests::TYPES, true) ? $request->query('type') : null;
        $status = in_array($request->query('status'), AdminRequests::FILTERS, true) ? $request->query('status') : 'open';

        return Inertia::render('admin/requests', [
            ...AdminConsole::frame(),
            'filters' => ['type' => $type, 'status' => $status],
            'requests' => AdminRequests::list($type, $status),
            'decided' => AdminRequests::decided(),
            'options' => [
                'maxReason' => AdminDecision::MAX_REASON,
                'minReason' => AdminDecision::MIN_REASON,
                'maxRows' => AdminRequests::MAX_ROWS,
                'maxDecided' => AdminRequests::MAX_DECIDED,
            ],
        ]);
    }

    /** Contacted or closed, with a note (3 to 300 characters) kept for the team; the page sends the version it showed. */
    public function decide(Request $request, string $type, string $id): RedirectResponse
    {
        abort_unless(in_array($type, AdminRequests::TYPES, true), 404);
        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(AdminRequests::DECISIONS)],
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

        AdminRequests::decide($request->user(), $type, (int) $id, $data['decision'], $reason, $data['version']);

        return back();
    }

    public function undo(Request $request, string $decision): RedirectResponse
    {
        AdminRequests::undo($request->user(), (int) $decision);

        return back();
    }
}
