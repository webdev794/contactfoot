<?php

namespace App\Http\Controllers;

use App\Models\Offer;
use App\Models\User;
use App\Services\OfferBoard;
use App\Services\OfferSearch;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Opportunities page: the public offers board (only Offer::publiclyVisible() offers). */
class OpportunitiesController extends Controller
{
    public const PER_PAGE = 20;

    public const MAX_SHOWN = 200;

    public function __invoke(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $filters = OfferSearch::normalise($request->query());
        if (! $user) {
            unset($filters['saved']);
        }
        $shown = min(self::MAX_SHOWN, max(self::PER_PAGE, (int) $request->query('shown', self::PER_PAGE)));

        $savedIds = OfferBoard::savedVisibleIds($user);
        $query = OfferSearch::apply(Offer::publiclyVisible(), $filters, app()->getLocale(), $savedIds);
        $ranked = OfferBoard::ranked($query, $user);
        $page = $ranked->take($shown);

        $applied = $user ? $user->applications()->whereIn('offer_id', $page->pluck('id'))->pluck('offer_id')->all() : [];
        // Why the viewer could not apply, per offer (same rule as Application::submit()).
        $blocks = [];
        if ($user) {
            foreach ($page as $offer) {
                if (! in_array($offer->id, $applied, true) && ($reason = $user->applyBlockReason($offer))) {
                    $blocks[$offer->id] = $reason;
                }
            }
        }
        $context = ['saved' => $savedIds, 'applied' => $applied, 'blocks' => $blocks];

        return Inertia::render('opportunities/index', [
            'stats' => OfferBoard::heroStats(),
            'filters' => (object) $filters,
            'options' => OfferSearch::options(),
            'offers' => $page->map(fn (Offer $o) => OfferBoard::card($o, $context))->values(),
            'total' => $ranked->count(),
            'shown' => $shown,
            'perPage' => self::PER_PAGE,
            'savedCount' => count($savedIds),
            'viewer' => $user ? [
                'role' => $user->role,
                'candidate' => OfferBoard::isCandidate($user),
                // "Guardian required" tag: a minor player without a consented guardian.
                'guardian_required' => $user->isMinor() && ! $user->hasLinkedGuardian(),
            ] : null,
            'applications' => $user ? OfferBoard::myApplications($user) : [],
            'passport' => $user ? OfferBoard::passportCard($user) : null,
            'videos' => $user ? OfferBoard::myVideos($user) : [],
            'activity' => OfferBoard::activity(),
        ]);
    }
}
