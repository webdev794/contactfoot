<?php

namespace App\Http\Controllers;

use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use App\Services\ProfileReports;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/**
 * "Report this profile" (decisions.md 2026-12-31, ProfileReports): the dialog of the cards of Network › Coaches, Licensed
 * agents, Photographers and Sponsors and of the public player card. Same rules as the trial day and virtual trial reports:
 * signed-in members only (guests are sent to sign in), a reason, optional details, an anonymous option; one open report
 * per person, profile and reason (sending it again adds nothing); 10 an hour per account, besides the route's "reports"
 * limiter. Only a profile shown now, never one's own. Nothing is hidden by a report: the team decides.
 */
class ProfileReportsController extends Controller
{
    /** A directory's card: $user is the card's id (the profile's account). */
    public function directory(Request $request, string $directory, User $user): RedirectResponse
    {
        return $this->report($request, ProfileReports::onDirectory($directory, $user));
    }

    /** The public player card (/card/{token}). */
    public function card(Request $request, string $token): RedirectResponse
    {
        return $this->report($request, PlayerProfile::findCard($token));
    }

    private function report(Request $request, ?Model $profile): RedirectResponse
    {
        /** @var User $reporter */
        $reporter = $request->user();
        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(ProfileReports::TYPES)],
            'anonymous' => ['boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
        ], ['type.*' => 'messages.errors.report_type', 'anonymous.*' => 'messages.errors.report_type', 'description.*' => 'messages.errors.report_details']);

        if ($reporter->isSuspended()) {
            return back()->withErrors(['report' => 'suspended']);
        }
        if ($profile === null || $profile->getAttribute('user_id') === $reporter->id) {
            return back()->withErrors(['report' => 'not_available']);
        }

        // Same person, same profile, same reason: one OPEN report is enough. Once the team closed it, a new one is saved.
        $reportKey = ['reporter_id' => $reporter->id, 'reportable_type' => $profile->getMorphClass(), 'reportable_id' => $profile->getKey(), 'type' => $data['type']];
        if (Report::unhandled()->where($reportKey)->exists()) {
            return back();
        }

        $key = 'profile-report:'.$reporter->id;
        if (RateLimiter::tooManyAttempts($key, ProfileReports::PER_HOUR)) {
            return back()->withErrors(['report' => 'rate_limited']);
        }
        RateLimiter::hit($key, 3600);

        Report::openOnce($reportKey, [
            'is_anonymous' => (bool) ($data['anonymous'] ?? false),
            'description' => $data['description'] ?? null,
        ]);

        return back();
    }
}
