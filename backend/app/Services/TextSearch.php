<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Normalizer;

/**
 * "Contains" searches on names and emails, case aside in every script (Administration › Accounts, Contactfoot Protect's
 * agent check). SQLite's LOWER() and LIKE fold ASCII letters only, so a LIKE on mb_strtolower() of the typed text never
 * found a name with a capital non-ASCII letter, even typed exactly ("Étoile", "Иван", B152). The database only narrows
 * the rows down (likePattern: ASCII letters lowered, "%" and "_" typed as text, any run of other characters matches
 * anything); matches() decides in PHP with Unicode lower case on NFC text, so the result is the same on SQLite and
 * MySQL. Accents count as typed ("Etoile" does not find "Étoile").
 */
final class TextSearch
{
    /** Rows read from the database at a time while looking for matches. */
    private const CHUNK = 500;

    /**
     * Keys of the rows of $query, in its order, whose $columns contain $q (case aside), at most $limit.
     *
     * @param  list<string>  $columns
     * @return list<int|string>
     */
    public static function keys(Builder $query, array $columns, string $q, int $limit): array
    {
        $like = self::likePattern($q);
        $key = $query->getModel()->getKeyName();
        $query->where(function (Builder $w) use ($columns, $like) {
            foreach ($columns as $column) {
                $w->orWhereRaw('LOWER('.$column.") LIKE ? ESCAPE '!'", [$like]);
            }
        })->select([$key, ...$columns]);

        $keys = [];
        foreach ($query->lazy(self::CHUNK) as $row) {
            foreach ($columns as $column) {
                if (self::matches($row->getAttribute($column), $q)) {
                    $keys[] = $row->getKey();
                    break;
                }
            }
            if (count($keys) >= $limit) {
                break;
            }
        }

        return $keys;
    }

    /** LIKE pattern for "LOWER(column) LIKE ? ESCAPE '!'" ("!" escapes the same way on SQLite and MySQL). */
    public static function likePattern(string $q): string
    {
        // NFC first: an "E" typed with a separate accent is the one letter "É", not an ASCII "E". Bytes 0x80–0xFF are
        // the parts of UTF-8 characters other than ASCII; each run of them becomes a "%".
        $ascii = preg_split('/[\x80-\xFF]+/', self::nfc($q)) ?: [$q];
        $parts = array_map(fn (string $part) => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($part)), $ascii);

        return '%'.implode('%', $parts).'%';
    }

    /** $text contains $q, case aside (Unicode lower case on NFC: "É" typed as "E" + accent is the same letter). */
    public static function matches(?string $text, string $q): bool
    {
        return str_contains(mb_strtolower(self::nfc((string) $text), 'UTF-8'), mb_strtolower(self::nfc($q), 'UTF-8'));
    }

    private static function nfc(string $text): string
    {
        $nfc = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($nfc) ? $nfc : $text;
    }
}
