<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminDecision;
use App\Services\AdminCareerChecks;
use App\Services\AdminConsole;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration › Career checks (/admin/career-checks; admin accounts only: routes/web.php): find a player and mark one
 * of their My career entries "Checked at a trial day" or back to "Declared", with a reason the player reads
 * (AdminCareerChecks). Each search is a page visit with the admin-search limiter (it lists emails); decisions use
 * admin-actions. Errors are translation keys (admin.errors.*).
 */
class CareerChecksController extends Controller
{
    public function show(Request $request): Response
    {
        $raw = $request->query('q');
        $q = mb_substr(TypedText::clean(is_string($raw) ? $raw : ''), 0, AdminCareerChecks::MAX_QUERY);
        $requestedOnly = $request->boolean('requested');
        $tooShort = $q !== '' && mb_strlen($q) < AdminCareerChecks::MIN_QUERY;
        $searched = ($q !== '' && ! $tooShort) || $requestedOnly;

        return Inertia::render('admin/career-checks', [
            ...AdminConsole::frame(),
            'query' => $q,
            'requestedOnly' => $requestedOnly,
            'queryTooShort' => $tooShort,
            'results' => $searched ? AdminCareerChecks::search($tooShort ? '' : $q, $requestedOnly) : null,
            'requestedCount' => AdminCareerChecks::requestedCount(),
            'options' => [
                'minQuery' => AdminCareerChecks::MIN_QUERY,
                'maxQuery' => AdminCareerChecks::MAX_QUERY,
                'maxResults' => AdminCareerChecks::MAX_RESULTS,
                'maxReason' => AdminDecision::MAX_REASON,
                'minReason' => AdminDecision::MIN_REASON,
            ],
        ]);
    }

    /** "Checked at a trial day" or back to "Declared": a reason of 3 to 300 characters, shown to the player. */
    public function decide(Request $request, string $entry): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(AdminCareerChecks::DECISIONS)],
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

        AdminCareerChecks::decide($request->user(), (int) $entry, $data['decision'], $reason, $data['version']);

        return back();
    }
}
