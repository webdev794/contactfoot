<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\GuardianInvitation;
use App\Models\Media;
use App\Models\Offer;
use App\Models\User;
use App\Models\VirtualTrial;
use App\Models\VirtualTrialSubmission;
use App\Services\AdminChecks;
use App\Services\AdminGuardians;
use App\Services\AdminSponsorTexts;
use App\Services\Codes;
use App\Services\OfferBoard;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Home page. Counters, recommended offers and next steps come from the database.
 * Links are page ids (packages/shared/src/nav.ts), resolved with pagePath() in the page; an admin's counters and steps
 * also give `route`, the Ziggy name of the console tab where the work waits (Administration part 2b).
 */
class HomeController extends Controller
{
    public function __invoke(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        // Each kind of account gets its own Home (B28): players/coaches (and guests) see their own numbers and
        // recommended offers, clubs/academies their recruiting, admins the moderation queue, everyone else
        // (agents, scouts, photographers, sponsors) the board. No placeholder numbers for modules not built yet.
        // A suspended admin gets the board too: its counters and steps would link to the console, which refuses it (B151).
        $mode = match (true) {
            ! $user, OfferBoard::isCandidate($user) => 'candidate',
            $user->isClub() => 'club',
            $user->isActiveAdmin() => 'admin',
            default => 'member',
        };
        $passport = $user && $mode === 'candidate' ? OfferBoard::passportCard($user) : null;
        $club = $mode === 'club' ? OfferBoard::clubCounters($user) : null;
        $savedOffers = ['key' => 'home.counters.saved_offers', 'value' => count(OfferBoard::savedVisibleIds($user)), 'page' => 'opportunities', 'query' => $user ? ['saved' => 1] : null];
        // Unread conversations (My space › Messages); the page refreshes it with the bell's poll.
        $unreadCount = $user ? Conversation::unreadCountFor($user) : 0;
        $unread = ['key' => 'home.counters.unread_messages', 'value' => $unreadCount, 'page' => 'messages'];
        $stats = OfferBoard::heroStats();

        switch ($mode) {
            case 'club':
                $counters = [
                    ['key' => 'home.counters.open_offers', 'value' => $club['open_offers'], 'page' => 'club_offers'],
                    ['key' => 'home.counters.applications_received', 'value' => $club['applications_received'], 'page' => 'club_offers'],
                    ['key' => 'home.counters.new_applications', 'value' => $club['new_applications'], 'page' => 'club_offers'],
                    $unread,
                ];
                break;
            case 'admin':
                $admin = OfferBoard::adminCounters();
                $counters = [
                    ['key' => 'home.counters.clubs_to_verify', 'value' => $admin['clubs_to_verify'], 'page' => 'admin'],
                    ['key' => 'home.counters.open_reports', 'value' => $admin['open_reports'], 'page' => 'admin', 'route' => 'admin.reports'],
                    ['key' => 'home.counters.open_offers', 'value' => $stats['open_offers'], 'page' => 'opportunities'],
                    ['key' => 'home.counters.new_today', 'value' => $stats['new_today'], 'page' => 'opportunities'],
                ];
                break;
            case 'member':
                $counters = [
                    ['key' => 'home.counters.open_offers', 'value' => $stats['open_offers'], 'page' => 'opportunities'],
                    ['key' => 'home.counters.new_today', 'value' => $stats['new_today'], 'page' => 'opportunities'],
                    $savedOffers,
                    $unread,
                ];
                break;
            default:
                $counters = [
                    ['key' => 'home.counters.applications', 'value' => $user ? $user->applications()->count() : 0, 'page' => 'opportunities'],
                    $savedOffers,
                    $unread,
                    // Virtual trials the player has sent to a club (drafts not counted).
                    ['key' => 'home.counters.virtual_trials_sent', 'value' => $user ? VirtualTrialSubmission::where('user_id', $user->id)->where('status', '!=', 'draft')->count() : 0, 'page' => 'virtual_trials'],
                ];
                // Same number as My passport (OfferBoard::completeness()).
                $counters[] = ['key' => 'home.counters.passport_complete', 'value' => $passport['completeness'] ?? 0, 'page' => 'passport', 'percent' => true];
        }

        return Inertia::render('home', [
            'stats' => $stats,
            'profile' => $user ? [
                'name' => $user->name,
                'role' => $user->role ?? 'player',
                'position' => $passport['position'] ?? null,
                'country' => $passport['country'] ?? null,
            ] : null,
            'mode' => $mode,
            'counters' => array_map(fn ($c) => array_filter($c, fn ($v) => $v !== null), $counters),
            // candidate: best matches not applied to yet · admin/member: newest offers · club: its own open offers.
            'recommended' => match ($mode) {
                'candidate' => OfferBoard::recommended($user)->map(fn (Offer $o) => OfferBoard::recommendedItem($o))->values(),
                'club' => [],
                default => OfferBoard::latest()->map(fn (Offer $o) => OfferBoard::recommendedItem($o))->values(),
            },
            // Why "Recommended" is empty for a signed-in player/coach (B45): "passport" while the passport is missing
            // or incomplete (completing it can bring matches), else "no_match" (no open offer fits their age or profile).
            'recommendedEmpty' => $user && $mode === 'candidate'
                ? (($passport['completeness'] ?? 0) < 100 ? 'passport' : 'no_match')
                : null,
            'clubOffers' => $mode === 'club' ? OfferBoard::clubOpenOffers($user) : [],
            // Published before (now all closed or expired): the empty box drops "yet".
            'clubHasPosted' => (bool) ($club['has_posted'] ?? false),
            // Unread conversations first (any account), then the steps of the account's kind.
            'nextSteps' => [
                ...($unreadCount > 0 ? [['key' => 'home.steps.unread', 'params' => ['count' => $unreadCount], 'page' => 'messages']] : []),
                ...$this->nextSteps($user, $mode, $passport, $club, $admin ?? null),
            ],
        ]);
    }

    /**
     * Derived from the user's real state, most useful first.
     *
     * Passport steps open the Edit popup (?edit=1) when the missing item is a passport field.
     *
     * @return list<array{key: string, page: string, params?: array<string, int>, percent?: int, query?: array<string, int>, route?: string}>
     */
    private function nextSteps(?User $user, string $mode, ?array $passport, ?array $club, ?array $admin): array
    {
        if (! $user) {
            return [['key' => 'home.steps.create_account', 'page' => 'home']];
        }

        $steps = [];
        if ($mode === 'admin') {
            // Part 2b: each step opens the console tab where that work waits (Verifications is the console's first tab).
            if ($admin['clubs_to_verify'] > 0) {
                $steps[] = ['key' => 'home.steps.verify_clubs', 'params' => ['count' => $admin['clubs_to_verify']], 'page' => 'admin', 'route' => 'admin'];
            }
            $profiles = AdminChecks::waitingTotal() - $admin['clubs_to_verify'];
            if ($profiles > 0) {
                $steps[] = ['key' => 'home.steps.check_profiles', 'params' => ['count' => $profiles], 'page' => 'admin', 'route' => 'admin'];
            }
            if ($admin['open_reports'] > 0) {
                $steps[] = ['key' => 'home.steps.check_reports', 'params' => ['count' => $admin['open_reports']], 'page' => 'admin', 'route' => 'admin.reports'];
            }
            $held = AdminGuardians::heldCount();
            if ($held > 0) {
                $steps[] = ['key' => 'home.steps.check_guardian_links', 'params' => ['count' => $held], 'page' => 'admin', 'route' => 'admin.guardians'];
            }
            $texts = AdminSponsorTexts::waitingCount();
            if ($texts > 0) {
                $steps[] = ['key' => 'home.steps.review_sponsor_texts', 'params' => ['count' => $texts], 'page' => 'admin', 'route' => 'admin.sponsor_texts'];
            }

            return $steps;
        }
        if ($mode === 'member') {
            // One real thing each role can do today; their own modules come later.
            return [match ($user->role) {
                'photographer' => ['key' => 'home.steps.photographer_page', 'page' => 'photographers'],
                'sponsor' => ['key' => 'home.steps.sponsor_page', 'page' => 'sponsors'],
                default => ['key' => 'home.steps.browse_offers', 'page' => 'opportunities'],
            }];
        }
        if ($club !== null) {
            if ($club['new_applications'] > 0) {
                $steps[] = ['key' => 'home.steps.review_applications', 'params' => ['count' => $club['new_applications']], 'page' => 'club_offers'];
            }
            if ($club['clubs_pending'] > 0) {
                $steps[] = ['key' => 'home.steps.club_verification', 'page' => 'clubs'];
            }

            // No offer on the board: post one (My posted offers opens its form with ?new=1). "Post your first offer"
            // only until the club has published once; after that (all closed or expired) "Post an offer".
            if ($club['has_club'] && $club['open_offers'] === 0) {
                $key = $club['has_posted'] ? 'home.steps.post_another_offer' : 'home.steps.post_offer';
                $steps[] = ['key' => $key, 'page' => 'club_offers', 'query' => ['new' => 1]];
            }

            return $steps;
        }

        // Guardian link (Q20): a child asked this account to be their parent or guardian (no emails yet: shown here).
        // Never for an account under 18 (B97).
        if (GuardianInvitation::shownTo($user)->whereHas('minor')->exists()) {
            $steps[] = ['key' => 'home.steps.guardian_invitation', 'page' => 'passport', 'query' => ['guardian' => 1]];
        }
        if ($passport === null) {
            $steps[] = ['key' => 'home.steps.create_passport', 'page' => 'passport', 'query' => ['edit' => 1]];
        } else {
            if ($user->isPlayer() && $user->dateOfBirth() === null) {
                $steps[] = ['key' => 'home.steps.add_birth_date', 'page' => 'passport', 'query' => ['edit' => 1]];
            }
            if ($passport['is_minor'] && ! $user->hasLinkedGuardian()) {
                $steps[] = ['key' => 'home.steps.link_guardian', 'page' => 'passport', 'query' => ['guardian' => 1]];
            }
            if ($passport['completeness'] !== null && $passport['completeness'] < 100) {
                $step = ['key' => 'home.steps.complete_passport', 'percent' => $passport['completeness'], 'page' => 'passport'];
                if (in_array($passport['next_missing'], PassportController::FORM_ITEMS, true)) {
                    $step['query'] = ['edit' => 1];
                }
                $steps[] = $step;
            }
        }
        if (! Media::where('user_id', $user->id)->where('kind', 'video')->exists()) {
            $steps[] = ['key' => 'home.steps.add_video', 'page' => 'video_studio'];
        }
        // Only when at least one open offer for the user's role accepts their age (Q16): e.g. a 15-year-old when
        // every offer starts at 16 gets no "first application" step (B45 follow-up).
        if (! $user->applications()->exists()
            && Offer::publiclyVisible()->where('role', $user->role)->get()
                ->contains(fn (Offer $o) => ! $user->isOutsideAgeRange($o->age_min, $o->age_max))) {
            $steps[] = ['key' => 'home.steps.first_application', 'page' => 'opportunities'];
        }
        if ($user->isPlayer() && VirtualTrial::publiclyVisible()->exists()
            && ! VirtualTrialSubmission::where('user_id', $user->id)->where('status', '!=', 'draft')->exists()) {
            $steps[] = ['key' => 'home.steps.first_trial', 'page' => 'virtual_trials'];
        }
        $lessons = Codes::list('training_lessons');
        $doneLessons = $user->trainingCompletions()->whereIn('lesson', $lessons)->count();
        if ($doneLessons < count($lessons)) {
            $steps[] = ['key' => 'home.steps.training_count', 'params' => ['done' => $doneLessons, 'count' => count($lessons)], 'page' => 'training'];
        }

        return $steps;
    }
}
