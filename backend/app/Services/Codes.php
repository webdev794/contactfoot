<?php

namespace App\Services;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use InvalidArgumentException;

/**
 * Read access to the shared code lists (config/codes.php -> packages/shared/src/codes/*.json).
 *
 *   Codes::list('positions')            ['goalkeeper', 'centre_back', ...]
 *   Codes::has('countries', 'CI')       true
 *   Codes::rule('offer_types')          Rule::in([...]) for form requests
 *   Codes::continentOf('MA')            'africa'
 */
class Codes
{
    /** @return list<string> */
    public static function list(string $name): array
    {
        $items = config("codes.$name");
        if (! is_array($items)) {
            throw new InvalidArgumentException("Unknown code list [$name].");
        }

        return array_values(array_map(fn ($item) => is_array($item) ? $item['code'] : $item, $items));
    }

    /** Full entries of an object list (countries, positions). @return list<array<string, mixed>> */
    public static function entries(string $name): array
    {
        return array_values(config("codes.$name", []));
    }

    public static function has(string $name, ?string $code): bool
    {
        return $code !== null && in_array($code, self::list($name), true);
    }

    public static function rule(string $name): In
    {
        return Rule::in(self::list($name));
    }

    public static function continentOf(?string $countryCode): ?string
    {
        foreach (self::entries('countries') as $country) {
            if ($country['code'] === $countryCode) {
                return $country['continent'];
            }
        }

        return null;
    }

    /** @return array{code: string, role: string, line: string, related: list<string>}|null */
    public static function position(?string $code): ?array
    {
        foreach (self::entries('positions') as $position) {
            if ($position['code'] === $code) {
                return $position;
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function positionsFor(string $role): array
    {
        return array_values(array_map(
            fn ($p) => $p['code'],
            array_filter(self::entries('positions'), fn ($p) => $p['role'] === $role),
        ));
    }
}
