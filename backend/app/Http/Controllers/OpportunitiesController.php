<?php

namespace App\Http\Controllers;

use App\Models\Offer;
use App\Models\User;
use App\Services\OfferBoard;
use App\Services\OfferSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Opportunities page: the public offers board (only Offer::publiclyVisible() offers). It shows "Found on the web" offers
 * (decisions.md 2026-12-31) with their tag and note: the board passes the viewer, so players under 18 or without a date of
 * birth never get them (in the list, the filters, the saved list or a ?offer= link).
 */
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
        $query = OfferSearch::apply(Offer::publiclyVisible($user), $filters, app()->getLocale(), $savedIds);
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
        [$focusId, $focus] = $this->focus($request, $user, $page, $savedIds);

        return Inertia::render('opportunities/index', [
            'stats' => OfferBoard::heroStats(),
            'filters' => (object) $filters,
            'options' => OfferSearch::options($user),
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
            'focusId' => $focusId,
            'focus' => $focus,
            'focusMissing' => $request->has('offer') && $focusId === null,
        ]);
    }

    /**
     * ?offer=<id> (links from Home and "My applications", B27): the offer to scroll to. When it is not in
     * the list shown (filters, "show more", or closed/hidden), its card comes separately: `available` false
     * means read-only (closed, hidden or club not verified; only people OfferPolicy::view allows, e.g. the
     * applicant). An offer the viewer may not see gives the same answer as one that does not exist.
     *
     * @return array{0: ?int, 1: ?array{offer: array, available: bool}}
     */
    private function focus(Request $request, ?User $user, Collection $page, array $savedIds): array
    {
        $id = $request->query('offer');
        if (! is_string($id) || ! ctype_digit($id) || strlen($id) > 10) {
            return [null, null];
        }
        $offer = Offer::with('club')->find((int) $id);
        if (! $offer || ! Gate::forUser($user)->allows('view', $offer)) {
            return [null, null];
        }
        if ($page->contains('id', $offer->id)) {
            return [$offer->id, null];
        }

        $available = $offer->isPubliclyVisible($user);
        if ($available) {
            $offer = OfferBoard::ranked(Offer::whereKey($offer->id), $user)->first();
        } else {
            $offer->setAttribute('match_score', null);
        }
        $applied = $user ? $user->applications()->where('offer_id', $offer->id)->exists() : false;
        $block = $user && $available && ! $applied ? $user->applyBlockReason($offer) : null;
        $card = OfferBoard::card($offer, [
            'saved' => $savedIds,
            'applied' => $applied ? [$offer->id] : [],
            'blocks' => $block ? [$offer->id => $block] : [],
        ]);

        return [$offer->id, ['offer' => $card, 'available' => $available]];
    }
}
