<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\Offer;
use App\Models\User;
use App\Services\OfferBoard;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Home page. Counters, recommended offers and next steps come from the database.
 * Links are page ids (packages/shared/src/nav.ts), resolved with pagePath() in the page.
 */
class HomeController extends Controller
{
    public function __invoke(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $isRecruiter = (bool) $user?->isClub();
        $passport = $user ? OfferBoard::passportCard($user) : null;

        if ($isRecruiter) {
            $club = OfferBoard::clubCounters($user);
            $counters = [
                ['key' => 'home.counters.open_offers', 'value' => $club['open_offers'], 'page' => 'clubs'],
                ['key' => 'home.counters.applications_received', 'value' => $club['applications_received'], 'page' => 'clubs'],
                ['key' => 'home.counters.new_applications', 'value' => $club['new_applications'], 'page' => 'clubs'],
                // TODO(messages): unread count once the messages table exists.
                ['key' => 'home.counters.unread_messages', 'value' => 0, 'page' => 'messages'],
            ];
        } else {
            $counters = [
                ['key' => 'home.counters.applications', 'value' => $user ? $user->applications()->count() : 0, 'page' => 'opportunities'],
                ['key' => 'home.counters.saved_offers', 'value' => count(OfferBoard::savedVisibleIds($user)), 'page' => 'opportunities', 'query' => $user ? ['saved' => 1] : null],
                // TODO(messages): unread count once the messages table exists.
                ['key' => 'home.counters.unread_messages', 'value' => 0, 'page' => 'messages'],
                // TODO(virtual trials): count once the virtual trials table exists.
                ['key' => 'home.counters.virtual_trials_sent', 'value' => 0, 'page' => 'virtual_trials'],
            ];
            // Coaches have no completeness rule yet: the counter is only shown when there is a value.
            if (! $user || $passport === null || $passport['completeness'] !== null) {
                $counters[] = ['key' => 'home.counters.passport_complete', 'value' => $passport['completeness'] ?? 0, 'page' => 'passport', 'percent' => true];
            }
        }

        return Inertia::render('home', [
            'stats' => OfferBoard::heroStats(),
            'profile' => $user ? [
                'name' => $user->name,
                'role' => $user->role ?? 'player',
                'position' => $passport['position'] ?? null,
                'country' => $passport['country'] ?? null,
            ] : null,
            'isRecruiter' => $isRecruiter,
            'counters' => array_map(fn ($c) => array_filter($c, fn ($v) => $v !== null), $counters),
            'recommended' => OfferBoard::recommended($user)->map(fn (Offer $o) => OfferBoard::recommendedItem($o))->values(),
            'nextSteps' => $this->nextSteps($user, $passport, $isRecruiter ? $club : null),
        ]);
    }

    /**
     * Derived from the user's real state, most useful first.
     *
     * @return list<array{key: string, page: string, params?: array<string, int>, percent?: int}>
     */
    private function nextSteps(?User $user, ?array $passport, ?array $club): array
    {
        if (! $user) {
            return [['key' => 'home.steps.create_account', 'page' => 'home']];
        }

        $steps = [];
        if ($club !== null) {
            if ($club['new_applications'] > 0) {
                $steps[] = ['key' => 'home.steps.review_applications', 'params' => ['count' => $club['new_applications']], 'page' => 'clubs'];
            }
            if ($club['clubs_pending'] > 0) {
                $steps[] = ['key' => 'home.steps.club_verification', 'page' => 'clubs'];
            }
            // TODO(club dashboard): "post an offer" step once clubs can publish from the site.
            return $steps;
        }

        if (! in_array($user->role, ['player', 'coach'], true)) {
            return $steps; // agents, scouts, photographers, sponsors, admins: their modules come later
        }

        if ($passport === null) {
            $steps[] = ['key' => 'home.steps.create_passport', 'page' => 'passport'];
        } else {
            if ($user->isPlayer() && $user->dateOfBirth() === null) {
                $steps[] = ['key' => 'home.steps.add_birth_date', 'page' => 'passport'];
            }
            if ($passport['is_minor'] && ! $user->hasLinkedGuardian()) {
                $steps[] = ['key' => 'home.steps.link_guardian', 'page' => 'passport'];
            }
            if ($passport['completeness'] !== null && $passport['completeness'] < 100) {
                $steps[] = ['key' => 'home.steps.complete_passport', 'percent' => $passport['completeness'], 'page' => 'passport'];
            }
        }
        if (! Media::where('user_id', $user->id)->where('kind', 'video')->exists()) {
            $steps[] = ['key' => 'home.steps.add_video', 'page' => 'video_studio'];
        }
        if (! $user->applications()->exists()) {
            $steps[] = ['key' => 'home.steps.first_application', 'page' => 'opportunities'];
        }
        // TODO(virtual trials, training, messages): steps once those modules have data.

        return $steps;
    }
}
