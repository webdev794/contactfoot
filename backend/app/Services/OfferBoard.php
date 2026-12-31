<?php

namespace App\Services;

use App\Http\Controllers\PassportController;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\Media;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Read side of the offers board, shared by the Opportunities page and Home.
 * Every list here starts from Offer::publiclyVisible() (CLAUDE.md data rules).
 */
class OfferBoard
{
    /** Offers published within this many hours count as "new today" in the hero. */
    public const NEW_TODAY_HOURS = 24;

    /** The hero's three headline numbers, used by every page that shows them. */
    public static function heroStats(): array
    {
        $visible = Offer::publiclyVisible();

        return [
            'open_offers' => (clone $visible)->count(),
            'countries_covered' => (clone $visible)->distinct()->count('country'),
            'new_today' => (clone $visible)->where('published_at', '>=', now()->subHours(self::NEW_TODAY_HOURS))->count(),
        ];
    }

    /** Players and coaches get a match score and can apply; other roles only browse. */
    public static function isCandidate(?User $user): bool
    {
        return $user !== null && in_array($user->role, ['player', 'coach'], true);
    }

    /**
     * Offers ranked for this viewer: by match score for players and coaches (ties: newest first),
     * newest first for everyone else. Each offer gets `match_score` (null when not scored).
     *
     * @return Collection<int, Offer>
     */
    public static function ranked(Builder $query, ?User $user): Collection
    {
        $offers = $query->with('club')->orderByDesc('published_at')->orderByDesc('id')->get();
        if (! self::isCandidate($user)) {
            return $offers->each(fn (Offer $o) => $o->setAttribute('match_score', null));
        }

        $candidate = MatchScore::candidate($user);
        // Stable sort: score desc, then the newest-first order above.
        $scored = $offers->values()->map(fn (Offer $o, int $i) => [$o, MatchScore::score($candidate, MatchScore::offerInput($o)), $i]);
        $sorted = $scored->sort(fn ($a, $b) => [$b[1], $a[2]] <=> [$a[1], $b[2]])->values();

        return $sorted->map(function ($row) use ($user) {
            [$offer, $score] = $row;
            // An offer for the other role is not a match at all: no percentage rather than "0%".
            $offer->setAttribute('match_score', $offer->role === $user->role ? $score : null);

            return $offer;
        });
    }

    /**
     * Top offers for Home's "Recommended for you" (players and coaches only, score above 0).
     * Offers the user already applied to are left out (B25): they are in "My applications". So are offers
     * whose age range the user is outside (Q16).
     */
    public static function recommended(?User $user, int $limit = 3): Collection
    {
        if (! self::isCandidate($user)) {
            return collect();
        }

        $query = Offer::publiclyVisible()->where('role', $user->role)
            ->whereNotIn('id', Application::where('user_id', $user->id)->select('offer_id'));

        // Offers the user can't apply to because of age (Q16) are not recommended; they stay on the board.
        return self::ranked($query, $user)
            ->filter(fn (Offer $o) => $o->match_score > 0 && ! $user->isOutsideAgeRange($o->age_min, $o->age_max))
            ->take($limit)
            ->values();
    }

    /** Newest offers on the board, for Home of users without a match score (agents, scouts, admins...). */
    public static function latest(int $limit = 3): Collection
    {
        return Offer::publiclyVisible()->with('club')->orderByDesc('published_at')->orderByDesc('id')->limit($limit)->get()
            ->each(fn (Offer $o) => $o->setAttribute('match_score', null));
    }

    /**
     * A club account's own offers on the board with their number of applications, newest first.
     *
     * @return list<array{id: int, position: ?string, type: string, country: string, closes_at: ?string, applications: int}>
     */
    public static function clubOpenOffers(User $user, int $limit = 5): array
    {
        return Offer::publiclyVisible()->whereIn('club_id', self::memberClubIds($user))
            ->withCount('applications')
            ->orderByDesc('published_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (Offer $o) => [
                'id' => $o->id,
                'position' => $o->position,
                'type' => $o->type,
                'country' => $o->country,
                'closes_at' => $o->deadline?->toDateString(),
                'applications' => (int) $o->applications_count,
            ])->all();
    }

    /** Admin counters for Home: work waiting in the admin console. */
    public static function adminCounters(): array
    {
        return [
            'clubs_to_verify' => Club::where('verification_status', 'pending')->count(),
            'open_reports' => Report::whereIn('status', ['open', 'reviewing'])->count(),
        ];
    }

    /** IDs of the user's saved offers that are still on the board (web offers as the board shows them to this user). @return list<int> */
    public static function savedVisibleIds(?User $user): array
    {
        if (! $user) {
            return [];
        }

        return Offer::publiclyVisible($user)
            ->whereIn('id', $user->savedOffers()->select('offers.id'))
            ->pluck('id')->all();
    }

    /** Card data for the offers list (no personal data of anyone but the viewer). */
    public static function card(Offer $offer, array $context = []): array
    {
        $club = $offer->club;

        return [
            'id' => $offer->id,
            'role' => $offer->role,
            'position' => $offer->position,
            'type' => $offer->type,
            'country' => $offer->country,
            'continent' => $offer->continent,
            'city' => $offer->city,
            'level' => $offer->level,
            'league' => $offer->league,
            'age_min' => $offer->age_min,
            'age_max' => $offer->age_max,
            'requirement' => $offer->requirement,
            'description' => $offer->description,
            'deadline' => $offer->deadline?->toDateString(),
            'is_new' => $offer->is_new,
            'is_womens' => $offer->is_womens,
            'club' => [
                'name' => $club?->name,
                'crest' => [$club?->crest_primary ?: '#0b5d3b', $club?->crest_secondary ?: '#ffffff'],
                'verified' => (bool) $club?->isVerified(),
            ],
            // "Found on the web" (decisions.md 2026-12-31): no club; who posted it, the site and its https link (Apply on the
            // original site), whether it is a demo example. Null for a club's offer.
            'web' => $offer->isWebOffer() ? [
                'organisation' => TypedText::clean($offer->organisation),
                'host' => $offer->sourceHost(),
                'url' => Offer::isValidSourceUrl($offer->source_url) ? $offer->source_url : null,
                'example' => (bool) $offer->is_example,
            ] : null,
            'match' => $offer->match_score,
            'saved' => in_array($offer->id, $context['saved'] ?? [], true),
            'applied' => in_array($offer->id, $context['applied'] ?? [], true),
            'apply_block' => $context['blocks'][$offer->id] ?? null,
        ];
    }

    /** Short line for Home's recommended list. */
    public static function recommendedItem(Offer $offer): array
    {
        return [
            'id' => $offer->id,
            'match' => $offer->match_score,
            'position' => $offer->position,
            'club' => $offer->club?->name,
            'country' => $offer->country,
            'type' => $offer->type,
            'closes_at' => $offer->deadline?->toDateString(),
        ];
    }

    /**
     * The viewer's applications with the 4-step tracker (sent, seen, trial_offered, contract).
     * `reached` = furthest step reached (0-3), from the status history so a declined
     * application still shows how far it went.
     */
    public static function myApplications(User $user, int $limit = 5): array
    {
        $steps = ['sent', 'seen', 'trial_offered', 'contract'];

        return $user->applications()
            ->with(['offer.club', 'statusHistory'])
            ->latest()
            ->limit($limit)
            ->get()
            ->map(function (Application $a) use ($steps) {
                $reached = 0;
                foreach ($a->statusHistory->pluck('to_status')->push($a->status) as $status) {
                    $i = array_search($status, $steps, true);
                    if ($i !== false) {
                        $reached = max($reached, $i);
                    }
                }

                return [
                    'id' => $a->id,
                    'offer_id' => $a->offer_id,
                    'position' => $a->offer?->position,
                    'role' => $a->offer?->role,
                    'club' => $a->offer?->club?->name,
                    'status' => $a->status,
                    'reached' => $reached,
                    'declined' => $a->status === 'declined',
                    'sent_at' => $a->created_at?->toIso8601String(),
                ];
            })->all();
    }

    /**
     * Passport summary for the side card and Home. Null when the user has no player/coach profile.
     * Completeness and the next missing item come from completeness() (same numbers as My passport).
     */
    public static function passportCard(User $user): ?array
    {
        $profile = self::ownProfile($user);
        if (! $profile) {
            return null;
        }
        $completeness = self::completeness($profile);
        $video = Media::where('user_id', $user->id)->where('kind', 'video')->latest()->first();
        $isPlayer = $profile instanceof PlayerProfile;

        return [
            'role' => $isPlayer ? 'player' : 'coach',
            // A coach: the name the cards show (CoachProfile::displayName, re-opened B148).
            'name' => $isPlayer ? ($profile->name ?: $user->name) : $profile->setRelation('user', $user)->displayName(),
            'position' => $isPlayer ? $profile->position : $profile->speciality,
            'age' => $profile->age,
            'country' => $profile->origin_country,
            'foot' => $isPlayer ? $profile->strong_foot : null,
            'current_club' => $profile->current_club,
            'licence' => $isPlayer ? null : $profile->declared_licence,
            'video' => $video ? ['title' => $video->title, 'seconds' => $video->duration_seconds] : null,
            'plan' => $profile->plan,
            'completeness' => $completeness['score'],
            'next_missing' => $completeness['next_missing'],
            // The missing item is filled in the passport's Edit popup (link with ?edit=1).
            'next_in_form' => in_array($completeness['next_missing'], PassportController::FORM_ITEMS, true),
            'is_minor' => $profile->isMinor(),
        ];
    }

    /** The passport of a player or coach account (other roles have none). */
    public static function ownProfile(User $user): PlayerProfile|CoachProfile|null
    {
        return match (true) {
            $user->isPlayer() => $user->playerProfile,
            $user->isCoach() => $user->coachProfile,
            default => null,
        };
    }

    /**
     * Completeness of a passport: score 0-100 (weights in the model), each item with its state, and the
     * next missing item (biggest gain first; equal weights keep the model's order).
     *
     * @return array{score: int, items: list<array{item: string, done: bool, weight: int}>, next_missing: ?string}
     */
    public static function completeness(PlayerProfile|CoachProfile $profile): array
    {
        $weights = $profile::COMPLETENESS_WEIGHTS;
        $done = $profile->completenessItems();
        $items = [];
        foreach ($weights as $item => $weight) {
            $items[] = ['item' => $item, 'done' => $done[$item], 'weight' => $weight];
        }
        $next = collect($weights)->filter(fn ($w, $item) => ! $done[$item])->sortDesc()->keys()->first();

        return ['score' => $profile->calculateCompleteness(), 'items' => $items, 'next_missing' => $next];
    }

    /** The user's own videos, to attach to an application. */
    public static function myVideos(User $user): array
    {
        return Media::where('user_id', $user->id)->where('kind', 'video')->latest()->get()
            ->map(fn (Media $m) => ['id' => $m->id, 'title' => $m->title, 'seconds' => $m->duration_seconds])
            ->all();
    }

    /**
     * Real board activity for the "scouting agent" panel: latest offers that went live and offers
     * taken down after a report or by moderators (club names of taken-down offers are not shown).
     */
    public static function activity(int $limit = 4): array
    {
        $added = Offer::publiclyVisible()->with('club')->orderByDesc('published_at')->limit($limit)->get()
            ->map(fn (Offer $o) => [
                'kind' => 'added',
                'club' => $o->club?->name,
                'position' => $o->position,
                'type' => $o->type,
                'reason' => null,
                'at' => $o->published_at?->toIso8601String(),
            ]);

        $removed = AuditLog::whereIn('action', ['offer.hidden', 'offer.removed'])
            ->where('target_type', (new Offer)->getMorphClass())
            ->latest('created_at')->latest('id')->limit($limit)->get()
            // Offers hidden because their club lost its verification are not "removed for a problem".
            ->reject(fn (AuditLog $l) => ($l->meta['reason'] ?? null) === 'club_not_verified')
            ->map(fn (AuditLog $l) => [
                'kind' => 'removed',
                'club' => null,
                'position' => null,
                'type' => null,
                'reason' => self::removalReason($l),
                'at' => $l->created_at?->toIso8601String(),
            ]);

        return $added->concat($removed)->sortByDesc('at')->take($limit)->values()->all();
    }

    /** reported_asks_for_money -> asks_for_money; anything else is a generic moderation reason. */
    private static function removalReason(AuditLog $log): string
    {
        $reason = (string) ($log->meta['reason'] ?? '');

        return str_starts_with($reason, 'reported_') ? 'reported' : 'moderated';
    }

    /** Clubs this user is a member of (club and academy accounts). @return list<int> */
    public static function memberClubIds(User $user): array
    {
        return $user->clubs()->pluck('clubs.id')->all();
    }

    /** Club counters for Home. */
    public static function clubCounters(User $user): array
    {
        $clubIds = self::memberClubIds($user);
        $offerIds = Offer::whereIn('club_id', $clubIds)->select('id');

        return [
            'open_offers' => Offer::publiclyVisible()->whereIn('club_id', $clubIds)->count(),
            'applications_received' => Application::whereIn('offer_id', $offerIds)->count(),
            'new_applications' => Application::whereIn('offer_id', $offerIds)->where('status', 'sent')->count(),
            'clubs_pending' => Club::whereIn('id', $clubIds)->where('verification_status', '!=', 'verified')->count(),
            'has_club' => $clubIds !== [],
            // Published at least once (now open, closed, expired or hidden): Home then says "Post an offer", not "first".
            'has_posted' => Offer::whereIn('club_id', $clubIds)->whereNotNull('published_at')->exists(),
        ];
    }
}
