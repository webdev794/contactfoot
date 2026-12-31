<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Filters of the offers board (query params, so URLs can be shared):
 *   role=player|coach, position=<code>, type=<code>, continent=<code>, country=<ISO>, q=<text>, saved=1,
 *   womens=1 (offers the club marked women's football, offers.is_womens; decisions.md 2026-12-29)
 * Always applied on top of Offer::publiclyVisible().
 */
class OfferSearch
{
    public const FILTERS = ['role', 'position', 'type', 'continent', 'country', 'q', 'saved', 'womens'];

    /** Valid filter values only (unknown codes are dropped, not errors: old shared links keep working). */
    public static function normalise(array $input): array
    {
        $f = [];
        if (in_array($input['role'] ?? null, ['player', 'coach'], true)) {
            $f['role'] = $input['role'];
        }
        foreach (['position' => 'positions', 'type' => 'offer_types', 'continent' => 'continents', 'country' => 'countries'] as $key => $list) {
            $value = $input[$key] ?? null;
            if (is_string($value) && Codes::has($list, $value)) {
                $f[$key] = $value;
            }
        }
        $q = is_string($input['q'] ?? null) ? trim(mb_substr($input['q'], 0, 80)) : '';
        if ($q !== '') {
            $f['q'] = $q;
        }
        if (in_array($input['saved'] ?? null, ['1', 1, true, 'true'], true)) {
            $f['saved'] = true;
        }
        if (in_array($input['womens'] ?? null, ['1', 1, true, 'true'], true)) {
            $f['womens'] = true;
        }

        return $f;
    }

    /** @param  list<int>  $savedIds */
    public static function apply(Builder $query, array $f, string $locale, array $savedIds = []): Builder
    {
        foreach (['role', 'position', 'type', 'country'] as $key) {
            if (isset($f[$key])) {
                $query->where($key, $f[$key]);
            }
        }
        if (isset($f['continent'])) {
            $query->inContinent($f['continent']);
        }
        if (! empty($f['saved'])) {
            $query->whereIn('id', $savedIds ?: [0]);
        }
        if (! empty($f['womens'])) {
            $query->where('is_womens', true);
        }
        if (isset($f['q'])) {
            $q = $f['q'];
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
            $countries = self::matchingCountries($q, $locale);
            $positions = self::matchingPositions($q, $locale);
            $query->where(function (Builder $w) use ($like, $countries, $positions) {
                $w->where('league', 'like', $like)
                    ->orWhere('city', 'like', $like)
                    ->orWhere('requirement', 'like', $like)
                    ->orWhereHas('club', fn (Builder $c) => $c->where('name', 'like', $like))
                    // A web offer's organisation (decisions.md 2026-12-31), as a club's name.
                    ->orWhere('organisation', 'like', $like)
                    ->orWhereIn('country', $countries ?: [''])
                    ->orWhereIn('position', $positions ?: ['']);
            });
        }

        return $query;
    }

    /** Country codes whose code or name (page language, English, French) contains the text. @return list<string> */
    public static function matchingCountries(string $q, string $locale): array
    {
        $languages = array_unique([$locale, 'en', 'fr']);
        $out = [];
        foreach (Codes::list('countries') as $code) {
            if (mb_strlen($q) === 2 && strtolower($code) === mb_strtolower($q)) {
                $out[] = $code;

                continue;
            }
            foreach ($languages as $lang) {
                $name = class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$code, $lang) : $code;
                if ($name && self::contains($name, $q)) {
                    $out[] = $code;
                    break;
                }
            }
        }

        return $out;
    }

    /** Position codes whose translated name (page language, English, French) contains the text. @return list<string> */
    public static function matchingPositions(string $q, string $locale): array
    {
        $labels = self::positionLabels(array_unique([$locale, 'en', 'fr']));
        $out = [];
        foreach (Codes::list('positions') as $code) {
            $names = [str_replace('_', ' ', $code), ...($labels[$code] ?? [])];
            foreach ($names as $name) {
                if (self::contains($name, $q)) {
                    $out[] = $code;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Position names from the shared locale files (positions.<code>), when present.
     * TODO(base-path/deploy): the release only ships backend/; copy packages/shared/src/i18n/locales
     * to backend/database/locales in deploy/make-release.ps1 so translated position search works live.
     * Until then live search matches English position names (from the codes).
     *
     * @param  list<string>  $languages
     * @return array<string, list<string>>
     */
    private static function positionLabels(array $languages): array
    {
        static $cache = [];
        $out = [];
        foreach ($languages as $lang) {
            if (! preg_match('/^[a-z]{2}$/', $lang)) {
                continue;
            }
            if (! array_key_exists($lang, $cache)) {
                $cache[$lang] = [];
                foreach ([base_path('../packages/shared/src/i18n/locales'), database_path('locales')] as $dir) {
                    $file = "$dir/$lang.json";
                    if (is_file($file)) {
                        $cache[$lang] = json_decode(file_get_contents($file), true) ?: [];
                        break;
                    }
                }
            }
            foreach ($cache[$lang] as $key => $text) {
                if (str_starts_with($key, 'positions.')) {
                    $out[substr($key, 10)][] = $text;
                }
            }
        }

        return $out;
    }

    /** Case- and accent-insensitive "contains" ("riviere" finds "Rivière"; Arabic/Chinese compared as typed). */
    private static function contains(string $haystack, string $needle): bool
    {
        if (str_contains(mb_strtolower($haystack), mb_strtolower($needle))) {
            return true;
        }
        $n = mb_strtolower(Str::ascii($needle));

        return trim($n) !== '' && str_contains(mb_strtolower(Str::ascii($haystack)), $n);
    }

    /**
     * Filter options that exist on the board right now (positions, types, continents, countries), for the viewer the board
     * shows web offers to ($webOffersFor: Offer::scopePubliclyVisible()).
     */
    public static function options(User|false|null $webOffersFor = false): array
    {
        $rows = Offer::publiclyVisible($webOffersFor)->select(['role', 'position', 'type', 'country', 'is_womens'])->get();
        $countries = $rows->pluck('country')->unique()->values();

        return [
            'positions' => $rows->whereNotNull('position')
                ->map(fn (Offer $o) => ['code' => $o->position, 'role' => $o->role])
                ->unique('code')->values()->all(),
            'types' => array_values(array_filter(Codes::list('offer_types'), fn ($t) => $rows->contains('type', $t))),
            // Code-list order (Africa first), not the order the offers happen to come in (B26).
            'continents' => array_values(array_intersect(Codes::list('continents'), $countries->map(fn ($c) => Codes::continentOf($c))->all())),
            'countries' => $countries->map(fn ($c) => ['code' => $c, 'continent' => Codes::continentOf($c)])->all(),
            // Women's football: listed offers marked by their club (the filter shows when there is one, or when it is on).
            'womens' => $rows->where('is_womens', true)->count(),
        ];
    }
}
