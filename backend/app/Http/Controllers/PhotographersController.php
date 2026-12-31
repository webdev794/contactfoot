<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\PhotoBooking;
use App\Models\PhotographerProfile;
use App\Models\PortfolioItem;
use App\Models\User;
use App\Services\Codes;
use App\Services\DirectoryPages;
use App\Services\OfferBoard;
use App\Services\TypedText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Network › Photographers (network_photographers.png; Book popup photographer_popup1/2.png; "Sign up as a
 * photographer" / Photographer Pro popup becomeaphotographerpro_popup1/2.png): public directory of photographer
 * accounts that filled in their profile and chose to be listed. Everything is declared (never "verified"); rates are
 * the photographer's own starting prices; no email/phone shown. "Book" sends a booking request as a message in
 * Messages (App\Models\PhotoBooking: Messages safety rules, B50). No payment: Photographer Pro is only a request
 * stored on the profile until the Plans page and payments exist. Errors are translation keys (photographers.errors.*).
 * Paging (decisions.md 2026-12-31 "Directories: paging past 300 profiles"): the first 300 photographers come with the
 * page as before; "Show more" loads the next ones (more(): JSON, the page's filters done here, App\Services\DirectoryPages).
 */
class PhotographersController extends Controller
{
    public const MAX_NAME = 80;

    public const MAX_CITY = 80;

    public const MAX_VENUE = 120;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        $all = $this->directory();
        ['rows' => $first, 'more' => $more] = DirectoryPages::slice($all, null, DirectoryPages::FIRST_PAGE, fn () => true);

        $own = $user?->isPhotographer() ? $user->photographerProfile()->first() : null;

        return Inertia::render('photographers/index', [
            'stats' => OfferBoard::heroStats(),
            'photographers' => $this->cards($first, $user),
            // Where "Show more" goes on (the position of the last photographer sent), null when all are on the page.
            'more' => $more,
            // The filters' option lists and the page's count line, over the whole directory, not only this page.
            'facets' => [
                'total' => count($all),
                'countries' => DirectoryPages::counts($all, fn (PhotographerProfile $p) => [$p->country]),
                'services' => DirectoryPages::counts($all, fn (PhotographerProfile $p) => $p->services ?? []),
                // "<country> <service>": both filters at once.
                'pairs' => DirectoryPages::counts($all, fn (PhotographerProfile $p) => array_map(fn ($s) => $p->country.' '.$s, $p->services ?? [])),
            ],
            'viewer' => [
                'id' => $user?->id,
                'isPhotographer' => (bool) $user?->isPhotographer(),
                // Why this account can't book at all (shown in the Book popup); the server checks again.
                'bookBlock' => match (true) {
                    $user === null => null,
                    $user->isSuspended() => 'suspended',
                    $user->isMinor() => 'minor',
                    Conversation::isProtected($user) => 'clubs_only',
                    default => null,
                },
                // Club staff book for their club (the conversation is the club's).
                'club' => $user ? PhotoBooking::clubOf($user)?->name : null,
                // The Contactfoot team hides or shows portfolio photos from the cards.
                'isTeam' => (bool) $user?->isActiveAdmin(),
            ],
            'myProfile' => $own ? [
                ...$this->profileData($own),
                'listed' => $own->listed,
                // Hidden by the Contactfoot team after a report (decisions.md 2026-12-31), with the reason it gave.
                'teamHidden' => $own->teamHidden(),
                'pro_requested_at' => $own->pro_requested_at?->toIso8601String(),
            ] : null,
            // The photographer's own portfolio (every photo, with whether it is public now) and the upload rules.
            'myPortfolio' => $user?->isPhotographer() ? PhotographerPortfolioController::own($user) : null,
            'options' => [
                'countries' => array_map(fn ($c) => ['code' => $c['code'], 'continent' => $c['continent']], Codes::entries('countries')),
                'continents' => Codes::list('continents'),
                'services' => Codes::list('photo_services'),
                'currencies' => Codes::list('currencies'),
                'deliveryHours' => PhotographerProfile::DELIVERY_HOURS,
                'maxName' => self::MAX_NAME,
                'maxCity' => self::MAX_CITY,
                'maxVenue' => self::MAX_VENUE,
                'maxReason' => PortfolioItem::MAX_REASON,
                'maxRate' => PhotographerProfile::MAX_RATE,
                'maxMessage' => Message::MAX_LENGTH,
                'bookFrom' => today()->addDay()->toDateString(),
                'bookTo' => today()->addDays(PhotoBooking::MAX_DAYS_AHEAD)->toDateString(),
            ],
            'openEdit' => $request->boolean('edit') && (bool) $user?->isPhotographer(),
        ]);
    }

    /**
     * "Show more" (JSON): the next photographers after the cursor `after` in the page's country and service, in the
     * directory's order. Same rules as the first page for every viewer (listed, photographer account not suspended;
     * portfolio photos as this viewer may see them).
     */
    public function more(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        $after = DirectoryPages::after($request, 1);
        $filters = $request->validate([
            'country' => ['nullable', 'string', Codes::rule('countries')],
            'service' => ['nullable', 'string', Codes::rule('photo_services')],
        ]);

        $keep = fn (PhotographerProfile $p): bool => (! ($filters['country'] ?? null) || $p->country === $filters['country'])
            && (! ($filters['service'] ?? null) || in_array($filters['service'], $p->services ?? [], true));
        ['rows' => $rows, 'more' => $more] = DirectoryPages::slice($this->directory(), $after, DirectoryPages::PAGE, $keep);

        return response()->json(['items' => $this->cards($rows, $user), 'more' => $more]);
    }

    /** A photographer account saves its own directory profile (created on first save). No payment is taken. */
    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isPhotographer(), 403);
        abort_if($user->isSuspended(), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:'.self::MAX_NAME],
            'city' => ['required', 'string', 'max:'.self::MAX_CITY],
            'country' => ['required', 'string', Codes::rule('countries')],
            'services' => ['required', 'array', 'min:1'],
            'services.*' => ['string', Codes::rule('photo_services')],
            'rate_from' => ['nullable', 'integer', 'min:1', 'max:'.PhotographerProfile::MAX_RATE],
            'rate_currency' => ['nullable', 'required_with:rate_from', 'string', Codes::rule('currencies')],
            'delivery_hours' => ['nullable', 'integer', Rule::in(PhotographerProfile::DELIVERY_HOURS)],
            'listed' => ['sometimes', 'boolean'],
            'pro_requested' => ['sometimes', 'boolean'],
        ], [
            'name.*' => 'photographers.errors.name',
            'city.*' => 'photographers.errors.city',
            'country.*' => 'photographers.errors.country',
            'services.*' => 'photographers.errors.services',
            'rate_from.*' => 'photographers.errors.rate',
            'rate_currency.*' => 'photographers.errors.currency',
            'delivery_hours.*' => 'photographers.errors.delivery',
            'listed.*' => 'photographers.errors.invalid',
            'pro_requested.*' => 'photographers.errors.invalid',
        ]);

        // B154: stored without direction controls (shown in the order typed, as the Administration page shows them).
        $text = fn (?string $v) => ($v = trim(preg_replace('/\s+/u', ' ', TypedText::withoutDirectionControls($v)))) === '' ? null : $v;
        $errors = array_filter(['name' => $text($data['name']) ? null : 'photographers.errors.name', 'city' => $text($data['city']) ? null : 'photographers.errors.city']);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $rate = $data['rate_from'] ?? null;
        // Services in the list's order, without repeats.
        $services = array_values(array_intersect(Codes::list('photo_services'), $data['services']));

        $profile = PhotographerProfile::firstOrNew(['user_id' => $user->id]);
        $profile->fill([
            'name' => $text($data['name']),
            'city' => $text($data['city']),
            'country' => $data['country'],
            'services' => $services,
            'rate_from' => $rate,
            'rate_currency' => $rate === null ? null : $data['rate_currency'],
            'delivery_hours' => $data['delivery_hours'] ?? null,
            'listed' => (bool) ($data['listed'] ?? true),
        ]);
        // Photographer Pro: only a request until payments exist; the first request date is kept.
        $pro = (bool) ($data['pro_requested'] ?? false);
        $profile->pro_requested_at = $pro ? ($profile->pro_requested_at ?? now()) : null;
        $profile->save();

        return to_route('photographers');
    }

    /** "Book" popup: a booking request sent as a message in Messages (then the conversation opens). */
    public function book(Request $request, User $user): RedirectResponse
    {
        /** @var User $me */
        $me = $request->user();
        // Only photographers shown in the directory can be booked (hidden or suspended: as if missing).
        abort_unless($user->isPhotographer() && $user->photographerProfile()->first()?->isInDirectory(), 404);
        $profile = $user->photographerProfile()->first();

        $data = $request->validate([
            'service' => ['required', 'string', Rule::in($profile->services ?? [])],
            'match_date' => ['required', 'date_format:Y-m-d', 'after:today', 'before_or_equal:'.today()->addDays(PhotoBooking::MAX_DAYS_AHEAD)->toDateString()],
            'venue' => ['required', 'string', 'max:'.self::MAX_VENUE],
            'message' => ['required', 'string', 'max:'.Message::MAX_LENGTH],
        ], [
            'service.*' => 'photographers.errors.service',
            'match_date.required' => 'photographers.errors.date_required',
            'match_date.*' => 'photographers.errors.date_invalid',
            'venue.*' => 'photographers.errors.venue',
            'message.required' => 'photographers.errors.message_required',
            'message.*' => 'photographers.errors.message_invalid',
        ]);
        $venue = trim(preg_replace('/\s+/u', ' ', TypedText::withoutDirectionControls($data['venue'])));
        $message = trim(preg_replace("/[ \t]+/u", ' ', str_replace("\r\n", "\n", TypedText::withoutDirectionControls($data['message']))));
        if ($venue === '') {
            throw ValidationException::withMessages(['venue' => 'photographers.errors.venue']);
        }
        if ($message === '') {
            throw ValidationException::withMessages(['message' => 'photographers.errors.message_required']);
        }
        $date = Carbon::parse($data['match_date']);
        if ($reason = PhotoBooking::blockReason($me, $user, $date, $data['service'])) {
            throw ValidationException::withMessages(['book' => $reason]);
        }

        $booking = PhotoBooking::send($me, $user, $data['service'], $date, $venue, $message);

        return to_route('messages', ['c' => $booking->conversation_id]);
    }

    /**
     * Every photographer in the directory by position (App\Services\DirectoryPages): profiles checked by Contactfoot
     * first, profiles the team could not confirm last (Administration), then the name (the order the page always had).
     *
     * @return array<string, PhotographerProfile>
     */
    private function directory(): array
    {
        $rows = [];
        foreach (PhotographerProfile::inDirectory()->get() as $p) {
            $rows[self::position($p)] = $p;
        }

        return $rows;
    }

    private static function position(PhotographerProfile $p): string
    {
        return DirectoryPages::position((string) self::checkRank($p), (string) $p->name, $p->user_id);
    }

    /**
     * The cards of one page, with their portfolio (decisions.md 2026-12-31: public photos on each card; the team also
     * sees the ones it hid), loaded for these photographers only.
     *
     * @param  list<PhotographerProfile>  $rows
     * @return list<array<string, mixed>>
     */
    private function cards(array $rows, ?User $user): array
    {
        $portfolios = PhotographerPortfolioController::forCards(array_map(fn (PhotographerProfile $p) => $p->user_id, $rows), $user);

        return array_map(fn (PhotographerProfile $p) => [
            'id' => $p->user_id,
            ...$this->profileData($p),
            'portfolio' => $portfolios[$p->user_id] ?? [],
            // The photographer's place in the directory's order (merging "Show more" pages in the browser).
            'pos' => self::position($p),
        ], $rows);
    }

    /** @return array<string, mixed> what the directory shows of a profile (all declared by the photographer) */
    private function profileData(PhotographerProfile $p): array
    {
        return [
            'name' => $p->name,
            'city' => $p->city,
            'country' => $p->country,
            'services' => $p->services ?? [],
            'rate_from' => $p->rate_from,
            'rate_currency' => $p->rate_currency,
            'delivery_hours' => $p->delivery_hours,
            'checked' => $p->checked_at !== null,
            // The Contactfoot team could not confirm the profile (Administration page).
            'not_confirmed' => $p->not_confirmed_at !== null,
        ];
    }

    /** Page order: checked (0), declared (1), not confirmed (2). */
    private static function checkRank(PhotographerProfile $p): int
    {
        return ['checked' => 0, 'declared' => 1, 'not_confirmed' => 2][$p->checkState()];
    }
}
