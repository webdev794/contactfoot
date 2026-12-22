<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Data › "Compare offers" (data_compareoffers.png; spec: "Scores up to three contract offers and flags risks"): a
 * rule-based comparison of up to three job or trial offers a player received (not AI, Q15). Public page (guests too).
 *
 * Everything is computed in the browser (packages/shared/src/compareOffers.ts): nothing typed on the page (club,
 * salary, conditions) is sent to the server or stored, so there is no endpoint, no rate limit and nothing to export or
 * erase. The page only gets the hero numbers, the code lists and a few facts about the viewer's own account:
 * - under 18 by date of birth (players and coaches): "I am under 18" is ticked and cannot be unticked;
 * - a parent or guardian whose link to a child counts (Q19): told they can tick the box for the child (B207);
 * - their own country (passport residence, else origin): under 18, an offer in another country gets the FIFA warning
 *   on international transfers of minors (RSTP art. 19). Without it the page asks for the country, in the browser
 *   only (B201). Nothing about the child is sent, not even its country.
 * The page's own props hold no name, email, date of birth or id of anyone (the site-wide auth.user, shared on every
 * page, is the viewer's own account).
 */
class CompareOffersController extends Controller
{
    public function __invoke(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $profile = $user?->isPlayer() ? $user->playerProfile : ($user?->isCoach() ? $user->coachProfile : null);
        $guardian = $user?->isConsentedGuardian() ?? false;

        return Inertia::render('compare-offers/index', [
            'stats' => OfferBoard::heroStats(),
            'viewer' => [
                'signedIn' => $user !== null,
                'minor' => $user?->isMinor() ?? false,
                // A player or coach whose passport has no date of birth: the page says the box is theirs to tick. Not a
                // parent whose link counts: Q19 counts them as adults, and they get the parent's hint instead (B207).
                'noBirthDate' => $user !== null && ($user->isPlayer() || $user->isCoach()) && $user->dateOfBirth() === null && ! $guardian,
                'guardian' => $guardian,
                'homeCountry' => $profile?->residence_country ?: ($profile?->origin_country ?: null),
            ],
            'options' => [
                'levels' => Codes::list('value_league_levels'),
                'countries' => array_map(fn ($c) => ['code' => $c['code'], 'continent' => $c['continent']], Codes::entries('countries')),
                'continents' => Codes::list('continents'),
            ],
        ]);
    }
}
