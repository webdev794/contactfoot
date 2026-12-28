<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Models\Offer;
use App\Models\TrialDay;
use App\Services\OfferBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phone app, Home screen (parts 1 and 6, decisions.md 2026-12-24 and 2026-12-28). Only what the website shows a guest:
 * - `stats`: the website Home's hero numbers (OfferBoard::heroStats, publicly visible offers only);
 * - `offers`: the 3 newest publicly visible offers (Offer::publiclyVisible, as the board);
 * - `trial_days`: the next 3 trial days of the public list (TrialDay::publiclyVisible: published, free trial declared,
 *   verified club, from today; cancelled, hidden or removed ones are not "published"), in the list's order;
 * - `app`: the newest app version and its download address from config/mobile_app.php (both null = no notice).
 * Only the fields a card needs: codes (positions, offer types, levels: translated by the app from the shared locale
 * files), the club's name, the city, the country's name in the app's language (?lang=, else the phone's
 * Accept-Language, else French: phones have no country names of their own), dates. No contact data, no description, no
 * id but the offer's and the trial day's (the website's own links: /opportunities?offer=, /trial-days?event=).
 * Stateless (no session): the same answer for a guest and a member.
 */
class HomeController extends Controller
{
    /** How many offers and trial days Home shows. */
    public const LIST_SIZE = 3;

    /** @var array<string, ?string> */
    private array $countryNames = [];

    public function __invoke(Request $request): JsonResponse
    {
        $locale = $this->locale($request);

        $offers = Offer::publiclyVisible()->with('club:id,name')
            ->orderByDesc('published_at')->orderByDesc('id')->limit(self::LIST_SIZE)->get();
        $days = TrialDay::publiclyVisible()->with('club:id,name')
            ->withCount(['registrations as registered_count' => fn ($q) => $q->where('status', 'registered')])
            ->orderBy('event_date')->orderByRaw('start_time is null')->orderBy('start_time')->orderBy('id')
            ->limit(self::LIST_SIZE)->get();

        return response()->json([
            'stats' => OfferBoard::heroStats(),
            'lang' => $locale,
            'offers' => $offers->map(fn (Offer $o) => [
                'id' => $o->id,
                'role' => $o->role,
                'position' => $o->position,
                'type' => $o->type,
                'level' => $o->level,
                'club' => $o->club?->name,
                'city' => $o->city,
                'country' => $o->country,
                'country_name' => $this->countryName($o->country, $locale),
                'age_min' => $o->age_min,
                'age_max' => $o->age_max,
                'deadline' => $o->deadline?->toDateString(),
                'is_womens' => (bool) $o->is_womens,
            ])->values(),
            'trial_days' => $days->map(fn (TrialDay $d) => [
                'id' => $d->id,
                'title' => $d->title,
                'club' => $d->club?->name,
                'city' => $d->city,
                'country' => $d->country,
                'country_name' => $this->countryName($d->country, $locale),
                'date' => $d->event_date?->toDateString(),
                'time' => $d->start_time,
                'position' => $d->position,
                'age_min' => $d->age_min,
                'age_max' => $d->age_max,
                'is_womens' => (bool) $d->is_womens,
                'spots_left' => max(0, (int) $d->capacity - (int) $d->registered_count),
            ])->values(),
            'app' => self::appRelease(),
        ]);
    }

    /**
     * The newest app version and where to download it (config/mobile_app.php, env APP_LATEST_VERSION and
     * APP_DOWNLOAD_URL). Both null unless the version is 1 to 4 numbers ("1.2.0") and the address an http(s) URL.
     *
     * @return array{latest_version: ?string, download_url: ?string}
     */
    public static function appRelease(): array
    {
        $version = trim((string) config('mobile_app.latest_version'));
        $url = trim((string) config('mobile_app.download_url'));
        $ok = preg_match('/^\d{1,5}(\.\d{1,5}){0,3}$/', $version) === 1
            && strlen($url) <= 500
            && preg_match('~^https?://[^\s/?#]+~i', $url) === 1
            && filter_var($url, FILTER_VALIDATE_URL) !== false;

        return $ok ? ['latest_version' => $version, 'download_url' => $url] : ['latest_version' => null, 'download_url' => null];
    }

    /** The app's language (?lang=), else the phone's (Accept-Language), else the site's default (French). */
    private function locale(Request $request): string
    {
        $lang = $request->query('lang');
        if (is_string($lang) && isset(SetLocale::LOCALES[$lang])) {
            return $lang;
        }
        $codes = array_keys(SetLocale::LOCALES);
        $preferred = $request->header('Accept-Language') ? $request->getPreferredLanguage($codes) : null;

        return $preferred !== null && in_array($preferred, $codes, true) ? $preferred : SetLocale::DEFAULT;
    }

    /** The country's name in the language (PHP intl, as the website's search); null without intl (the app shows the code). */
    private function countryName(?string $code, string $locale): ?string
    {
        if (! $code || ! class_exists(\Locale::class)) {
            return null;
        }
        $key = $locale.':'.$code;
        if (! array_key_exists($key, $this->countryNames)) {
            $name = \Locale::getDisplayRegion('-'.$code, $locale);
            $this->countryNames[$key] = is_string($name) && $name !== '' && $name !== $code ? $name : null;
        }

        return $this->countryNames[$key];
    }
}
