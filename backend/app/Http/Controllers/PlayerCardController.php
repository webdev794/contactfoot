<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetLocale;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\ProfilePhoto;
use App\Services\TypedText;
use App\Services\Video\VideoStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shareable player card (decisions.md 2026-12-28). On My passport a player 18 or over (by date of birth) turns sharing on:
 * the public link /card/{token} (an unguessable token, PlayerProfile::CARD_TOKEN_LENGTH letters and digits); a new link
 * replaces the token (the old one stops at once); turning sharing off removes it. The public card (guests too) shows only
 * the player's public facts — never email, phone, the date of birth (an age group instead), private media, the estimated
 * value, documents, guardian data or the contract status — with Open Graph tags for link previews and noindex.
 * Any link that is off, replaced, of a suspended or deleted account or of someone now under 18 answers 404
 * (PlayerProfile::findCard). Texts: scripts/i18n/specs/69d-player-card.json; link previews: lang/<locale>/card.php.
 */
class PlayerCardController extends Controller
{
    /** Age groups shown instead of the age or the date of birth: [from, to] (to null = and over). */
    public const AGE_GROUPS = [[18, 20], [21, 23], [24, 26], [27, 29], [30, null]];

    /** At most this many career entries and videos on a card (the latest first). */
    public const MAX_ENTRIES = 20;

    public const MAX_VIDEOS = 6;

    public function __construct(private VideoStorage $videos) {}

    /** Sharing on (the link stays the same when it is already on). */
    public function share(Request $request): RedirectResponse
    {
        $this->shareable($request)->shareCard();

        return back();
    }

    /** A new link: the old one stops working at once. */
    public function renew(Request $request): RedirectResponse
    {
        $this->shareable($request)->newCardLink();

        return back();
    }

    /** Sharing off: the link stops working at once. Always allowed to the player (also under 18 or suspended). */
    public function stop(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isPlayer(), 403);
        $user->playerProfile()->first()?->stopSharingCard();

        return back();
    }

    /** The public card. */
    public function show(Request $request, string $token): Response
    {
        $profile = PlayerProfile::findCard($token);
        abort_if($profile === null, 404);
        /** @var User|null $viewer */
        $viewer = $request->user();
        $card = $this->card($profile, $token, $viewer);

        return Inertia::render('card/show', [
            'card' => $card,
            'viewer' => $this->viewer($profile, $viewer),
            // "Report this profile" (decisions.md 2026-12-31): anyone but the player; guests are asked to sign in first.
            'report' => $viewer?->id === $profile->user_id ? null : route('card.report', ['token' => $token]),
        ])->withViewData(['shareMeta' => $this->meta($card, $token, self::previewLocale($request, $profile))])
            ->toResponse($request)
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** The card's photo: the player's latest photo that is public by the Media rules, else 404. */
    public function photo(string $token): Response
    {
        $profile = PlayerProfile::findCard($token);
        $photo = $profile ? $this->publicPhoto($profile) : null;
        abort_if($photo === null, 404);

        return Storage::disk('local')->response($photo->file_path, null, [
            'Cache-Control' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /** The player's own passport, if the card may be shared (else a validation error with the reason's key). */
    private function shareable(Request $request): PlayerProfile
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isPlayer(), 403);
        abort_if($user->isSuspended(), 403);
        $profile = $user->playerProfile()->first();
        $reason = self::blockReason($user, $profile);
        if ($reason !== null) {
            throw ValidationException::withMessages(['card' => "player_card.errors.$reason"]);
        }

        return $profile;
    }

    /**
     * Why the player can't share a card now (no_profile, no_dob, minor, suspended, hidden: by the Contactfoot team after a
     * report, decisions.md 2026-12-31), or null.
     */
    public static function blockReason(User $user, ?PlayerProfile $profile): ?string
    {
        return match (true) {
            $user->isSuspended() => 'suspended',
            $profile === null => 'no_profile',
            $profile->isHiddenByTeam() => 'hidden',
            $profile->date_of_birth === null => 'no_dob',
            ! $profile->canShareCard() => 'minor',
            default => null,
        };
    }

    /** What My passport shows in "Share my player card" (players only). */
    public static function ownerData(User $user, ?PlayerProfile $profile): array
    {
        $reason = self::blockReason($user, $profile);
        $token = $reason === null ? $profile?->card_token : null;

        return [
            'block' => $reason,
            'url' => $token ? route('card.show', ['token' => $token]) : null,
            'since' => $token ? $profile->card_shared_at?->toDateString() : null,
            // The team's reason, only with block "hidden" (decisions.md 2026-12-31).
            ...($reason === 'hidden' ? ['reason' => $profile->team_hidden_reason] : []),
        ];
    }

    /** @return array<string, mixed> only the public facts of the card */
    private function card(PlayerProfile $p, string $token, ?User $viewer): array
    {
        $age = (int) $p->age;
        $group = collect(self::AGE_GROUPS)->first(fn (array $g) => $age >= $g[0] && ($g[1] === null || $age <= $g[1]));
        $photo = $this->publicPhoto($p);

        return [
            'name' => $p->displayName(),
            // The profile photo only when public by the Media rules (adult, marked public); ?v= changes with a new photo, so
            // browsers and chat apps that cached the old one fetch the new one.
            'photo' => $photo ? route('card.photo', ['token' => $token, 'v' => $photo->id]) : null,
            'position' => $p->position,
            'strong_foot' => $p->strong_foot,
            'height_cm' => $p->height_cm,
            'origin_country' => $p->origin_country,
            'second_nationality' => $p->second_nationality,
            'residence_country' => $p->residence_country,
            'age_group' => ['from' => $group[0], 'to' => $group[1]],
            'current_club' => TypedText::clean($p->current_club) ?: null,
            'completeness' => (int) $p->completeness,
            'career' => $p->careerEntries()->reorder()->orderByDesc('year')->orderByDesc('id')->limit(self::MAX_ENTRIES)->get()
                ->map(fn (CareerEntry $e) => [
                    'year' => $e->year,
                    'end_year' => CareerController::endYear($e),
                    'type' => $e->type,
                    'club_name' => TypedText::clean($e->club_name) ?: null,
                    'details' => TypedText::clean($e->title) ?: null,
                    'matches' => $e->matches,
                    'goals' => $e->goals,
                    'assists' => $e->assists,
                    'level' => $e->verification_level ?? 'declared',
                ])->values()->all(),
            'career_total' => $p->careerEntries()->count(),
            // Public videos only (Media::publiclyVisible: marked public and the owner a known adult).
            'videos' => Media::publiclyVisible()->where('user_id', $p->user_id)->where('kind', 'video')
                ->latest()->latest('id')->limit(self::MAX_VIDEOS)->get()
                ->map(fn (Media $m) => [
                    'title' => TypedText::clean($m->title) ?: null,
                    'category' => $m->category,
                    'seconds' => $m->duration_seconds,
                    // url, low_url (data saver) and size (decisions.md 2026-12-30)
                    ...$this->videos->playback($m, $viewer),
                ])->values()->all(),
        ];
    }

    /**
     * Who looks at the card: members of a verified club or academy open the player's passport through the existing pages
     * and their rules (Data › Compare players, only for players in the talent search); guests are asked to sign in.
     *
     * @return array<string, mixed>
     */
    private function viewer(PlayerProfile $p, ?User $viewer): array
    {
        if ($viewer === null) {
            return ['kind' => 'guest'];
        }
        if ($viewer->id === $p->user_id) {
            return ['kind' => 'owner'];
        }
        if (Club::recruitingFor($viewer) !== null) {
            $listed = PlayerProfile::inTalentSearch()->whereKey($p->id)->exists();

            return [
                'kind' => 'club',
                'compare' => $listed ? route('compare_players', ['player' => (string) $p->id]) : null, // as the For clubs cards' Compare button
            ];
        }

        return ['kind' => 'member'];
    }

    /** The member's CURRENT profile photo when it is public by the Media rules, never an older row (B285). */
    private function publicPhoto(PlayerProfile $p): ?Media
    {
        $photo = ProfilePhoto::of($p->user_id);

        return $photo && Media::publiclyVisible()->whereKey($photo->id)->exists() && Storage::disk('local')->exists($photo->file_path) ? $photo : null;
    }

    /**
     * The link preview's language (decisions.md 2026-12-30 "Player card: link previews per language"). The shared link has
     * no ?lang= (B266), and chat apps' servers (WhatsApp, Telegram, Facebook…) fetch it with no cookie and their own
     * server's Accept-Language, not the reader's: so the visitor's own choice counts first (?lang= on the address, the
     * language picked in this browser, the signed-in account's language), else the card owner's account language (the
     * people a player sends the card to mostly read the player's language), else the page's language.
     */
    public static function previewLocale(Request $request, PlayerProfile $p): string
    {
        return self::previewLocaleFor($request, $p->user);
    }

    /** The same rule for any shared page of a member (the player card, the Coach CV): $owner = the page's owner. */
    public static function previewLocaleFor(Request $request, ?User $owner): string
    {
        $account = $request->user()?->language;
        $chosen = SetLocale::fromCookie($request) ?? (SetLocale::isSupported($account) ? $account : null);
        if ($chosen !== null) {
            return $chosen;
        }
        $language = $owner?->language;

        return SetLocale::isSupported($language) ? $language : app()->getLocale();
    }

    /**
     * Link previews (WhatsApp, Facebook, X…): Open Graph tags in the page's HTML, in $locale (previewLocale). Title = name
     * + position; description = current club and country; image = the public photo, else the site's logo.
     *
     * @param  array<string, mixed>  $card
     * @return array<string, string>
     */
    private function meta(array $card, string $token, string $locale): array
    {
        $position = $card['position'] ? __("card.positions.{$card['position']}", [], $locale) : null;
        $position = $position === "card.positions.{$card['position']}" ? null : $position;
        $country = self::countryName($card['origin_country'] ?? $card['residence_country'], $locale);
        $description = implode(' · ', array_filter([$card['current_club'], $country]));

        return [
            'title' => $position ? __('card.title', ['name' => $card['name'], 'position' => $position], $locale) : $card['name'],
            'description' => $description !== '' ? $description : __('card.description', [], $locale),
            'image' => $card['photo'] ?? url('images/contactfoot-card.png'),
            'url' => route('card.show', ['token' => $token]),
            'locale' => str_replace('-', '_', $locale),
        ];
    }

    /** The country's name in the language (PHP intl), else its code. */
    public static function countryName(?string $code, string $locale): ?string
    {
        if (! $code) {
            return null;
        }
        if (class_exists(\Locale::class)) {
            $name = \Locale::getDisplayRegion('und_'.$code, $locale);
            if (is_string($name) && $name !== '' && $name !== $code) {
                return $name;
            }
        }

        return $code;
    }
}
