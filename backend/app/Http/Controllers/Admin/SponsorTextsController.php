<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminDecision;
use App\Services\AdminConsole;
use App\Services\AdminSponsorTexts;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration › Sponsor texts (/admin/sponsor-texts; admin accounts only: routes/web.php). New or changed texts of
 * sponsor profiles waiting for the team (B84), newest first: Approve, or Refuse with a reason the sponsor reads; the latest
 * decisions with Undo. Everything goes through AdminSponsorTexts (SponsorText model methods with audit_log,
 * admin_decisions, the sponsor's bell). Errors are translation keys (admin.errors.*).
 */
class SponsorTextsController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('admin/sponsor-texts', [
            ...AdminConsole::frame(),
            'waitingTexts' => AdminSponsorTexts::waiting(),
            'decided' => AdminSponsorTexts::decided(),
            'options' => [
                'maxReason' => AdminDecision::MAX_REASON,
                'minReason' => AdminDecision::MIN_REASON,
                'maxWaiting' => AdminSponsorTexts::MAX_WAITING,
                'maxDecided' => AdminSponsorTexts::MAX_DECIDED,
            ],
        ]);
    }

    /** Approve or refuse a waiting text: the page sends the version it showed; a refusal needs a reason (shown to the sponsor). */
    public function decide(Request $request, string $text): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(AdminSponsorTexts::DECISIONS)],
            'version' => ['required', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ], [
            'decision.*' => 'admin.errors.invalid',
            'version.*' => 'admin.errors.changed',
            'reason.*' => 'admin.errors.reason',
        ]);
        $reason = null;
        if ($data['decision'] === 'refuse') {
            $reason = TypedText::clean($data['reason'] ?? null);
            if (mb_strlen($reason) < AdminDecision::MIN_REASON || mb_strlen($reason) > AdminDecision::MAX_REASON) {
                throw ValidationException::withMessages(['reason' => 'admin.errors.reason']);
            }
        }

        AdminSponsorTexts::decide($request->user(), (int) $text, $data['decision'], $reason, $data['version']);

        return back();
    }

    /** Undo of the latest decision on a profile's texts (refused with admin.errors.changed when no longer possible). */
    public function undo(Request $request, string $decision): RedirectResponse
    {
        AdminSponsorTexts::undo($request->user(), (int) $decision);

        return back();
    }
}
