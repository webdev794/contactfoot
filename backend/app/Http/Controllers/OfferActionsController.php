<?php

namespace App\Http\Controllers;

use App\Exceptions\CannotApply;
use App\Models\Application;
use App\Models\Media;
use App\Models\Offer;
use App\Models\Report;
use App\Models\User;
use App\Services\Codes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Signed-in actions on an offer of the board: save / unsave, apply, report.
 * Errors come back as validation errors with a reason code the page translates
 * (apply: CannotApply reasons; report: rate_limited / not_available).
 */
class OfferActionsController extends Controller
{
    public const REPORTS_PER_HOUR = 10;

    public function save(Request $request, Offer $offer): RedirectResponse
    {
        // Only offers on the board can be starred (a hidden offer's id must not be confirmable).
        abort_unless($offer->isPubliclyVisible(), 404);
        $request->user()->savedOffers()->syncWithoutDetaching([$offer->id]);

        return back();
    }

    public function unsave(Request $request, Offer $offer): RedirectResponse
    {
        $request->user()->savedOffers()->detach($offer->id);

        return back();
    }

    public function apply(Request $request, Offer $offer): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:2000'],
            'media_id' => ['nullable', 'integer'],
        ]);

        if (! $offer->isPubliclyVisible()) {
            return back()->withErrors(['apply' => 'offer_closed']);
        }
        $media = null;
        if (! empty($data['media_id'])) {
            $media = Media::whereKey($data['media_id'])->where('user_id', $user->id)->where('kind', 'video')->first();
            if (! $media) {
                return back()->withErrors(['apply' => 'media_not_owned']);
            }
        }

        try {
            Application::submit($user, $offer, $data['message'] ?? null, $media);
        } catch (CannotApply $e) {
            return back()->withErrors(['apply' => $e->reason]);
        }

        return back();
    }

    public function report(Request $request, Offer $offer): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'type' => ['required', Codes::rule('report_types')],
            'anonymous' => ['boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
        ], ['type.*' => 'messages.errors.report_type', 'description.*' => 'messages.errors.report_details']);

        if (! $offer->isPubliclyVisible()) {
            return back()->withErrors(['report' => 'not_available']);
        }

        // Same person, same offer, same reason: one report is enough (no second auto-action).
        $already = Report::where('reporter_id', $user->id)
            ->where('reportable_type', $offer->getMorphClass())->where('reportable_id', $offer->id)
            ->where('type', $data['type'])->exists();
        if ($already) {
            return back();
        }

        $key = 'offer-report:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::REPORTS_PER_HOUR)) {
            return back()->withErrors(['report' => 'rate_limited']);
        }
        RateLimiter::hit($key, 3600);

        Report::create([
            'reporter_id' => $user->id,
            'is_anonymous' => (bool) ($data['anonymous'] ?? false),
            'type' => $data['type'],
            'reportable_type' => $offer->getMorphClass(),
            'reportable_id' => $offer->id,
            'description' => $data['description'] ?? null,
        ]);

        return back();
    }
}
