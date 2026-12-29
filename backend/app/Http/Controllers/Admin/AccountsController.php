<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PassportController;
use App\Models\AdminDecision;
use App\Models\User;
use App\Services\AdminAccounts;
use App\Services\AdminConsole;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration › Accounts (/admin/accounts; admin accounts only: routes/web.php). Find members by name or email (or
 * list the suspended accounts) and suspend or reactivate an account with a reason (AdminAccounts: only the status
 * changes, the site's rules for suspended accounts apply; never an admin account or one's own; nothing is deleted).
 * Each search is a page visit with its own limiter (admin-search). Errors are translation keys (admin.errors.*).
 */
class AccountsController extends Controller
{
    public function show(Request $request): Response
    {
        $raw = $request->query('q');
        $q = mb_substr(TypedText::clean(is_string($raw) ? $raw : ''), 0, AdminAccounts::MAX_QUERY);
        $suspendedOnly = $request->boolean('suspended');
        $tooShort = $q !== '' && mb_strlen($q) < AdminAccounts::MIN_QUERY;
        $searched = ($q !== '' && ! $tooShort) || $suspendedOnly;

        return Inertia::render('admin/accounts', [
            ...AdminConsole::frame(),
            'query' => $q,
            'suspendedOnly' => $suspendedOnly,
            'queryTooShort' => $tooShort,
            'results' => $searched ? AdminAccounts::search($tooShort ? '' : $q, $suspendedOnly, $request->user()) : null,
            'suspendedCount' => AdminAccounts::suspendedCount(),
            'options' => [
                'minQuery' => AdminAccounts::MIN_QUERY,
                'maxQuery' => AdminAccounts::MAX_QUERY,
                'maxResults' => AdminAccounts::MAX_RESULTS,
                'maxReason' => AdminDecision::MAX_REASON,
                'minReason' => AdminDecision::MIN_REASON,
                // B33 follow-up: the dates of birth a correction may give (as My passport).
                'minAge' => PassportController::MIN_AGE,
                'maxAge' => PassportController::MAX_AGE,
            ],
        ]);
    }

    public function suspend(Request $request, User $user): RedirectResponse
    {
        return $this->decide($request, $user, 'suspend');
    }

    public function reactivate(Request $request, User $user): RedirectResponse
    {
        return $this->decide($request, $user, 'reactivate');
    }

    /**
     * B33 follow-up (decisions.md 2026-12-29): correct the date of birth of a player's or coach's passport. The page sends
     * the date it showed (`shown`), the new date and a reason shown to the member (AdminAccounts::correctDateOfBirth).
     */
    public function correctDateOfBirth(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'shown' => ['required', 'string', 'date_format:Y-m-d'],
            'date_of_birth' => ['required', 'string', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:2000'],
        ], [
            'shown.*' => 'admin.errors.changed',
            'date_of_birth.*' => 'admin.errors.dob_invalid',
            'reason.*' => 'admin.errors.reason',
        ]);
        $reason = TypedText::clean($data['reason']);
        if (mb_strlen($reason) < AdminDecision::MIN_REASON || mb_strlen($reason) > AdminDecision::MAX_REASON) {
            throw ValidationException::withMessages(['reason' => 'admin.errors.reason']);
        }

        AdminAccounts::correctDateOfBirth($request->user(), $user, $data['date_of_birth'], $data['shown'], $reason);

        return back();
    }

    /** The page sends the status it showed; a reason is always needed (the suspension's is shown to the member). */
    private function decide(Request $request, User $user, string $action): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', Rule::in(['active', 'suspended'])],
            'reason' => ['required', 'string', 'max:2000'],
        ], [
            'status.*' => 'admin.errors.changed',
            'reason.*' => 'admin.errors.reason',
        ]);
        $reason = TypedText::clean($data['reason']);
        if (mb_strlen($reason) < AdminDecision::MIN_REASON || mb_strlen($reason) > AdminDecision::MAX_REASON) {
            throw ValidationException::withMessages(['reason' => 'admin.errors.reason']);
        }

        AdminAccounts::decide($request->user(), $user, $action, $reason, $data['status']);

        return back();
    }
}
