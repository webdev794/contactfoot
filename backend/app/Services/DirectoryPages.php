<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * "Show more" pages of the Network directories (Coaches, Licensed agents, Photographers; decisions.md 2026-12-31
 * "Directories: paging past 300 profiles"), the same way as Community's older posts. The first page is the one the
 * pages always had (the first FIRST_PAGE profiles in the directory's order, filtered in the browser); "Show more" asks
 * the server for the next PAGE profiles after a cursor, with the page's filters done here.
 *
 * Positions: a profile's place in the directory's order as one ASCII string, compared byte by byte (strcmp here, "<" in
 * the browser): "<order digits>.<hex of the name in ASCII lower case>.<user id on 10 digits>". The hex keeps the order
 * the pages always had (strcasecmp of the names; only their first NAME_BYTES bytes count, so a cursor stays short), "."
 * sorts before any hex digit so a name that starts a longer one comes first, and the id breaks ties. A cursor is the position of the last profile sent, so profiles added, changed
 * or removed meanwhile never shift a page: they show at their place on a later page, or after a reload.
 *
 * Search words: the browser folds the typed text (fold() of components/network/directory.tsx) and sends each word with
 * the codes whose names in the reader's language contain it (countries, positions, languages: the server has no names
 * of its own for them, they come from the browser's Intl and the site's texts). A profile matches a word when one of
 * its texts contains the word or one of its codes is in the word's lists, as in the browser. Words the browser does not
 * send (too many, or too common) only make a page wider: the browser checks every word again on what comes back.
 */
final class DirectoryPages
{
    /** Profiles on the first page (as before paging). */
    public const FIRST_PAGE = 300;

    /** Profiles on each "Show more" page. */
    public const PAGE = 100;

    /** Search words sent with a "Show more" page, and codes per word and list. */
    public const MAX_WORDS = 6;

    public const MAX_CODES = 60;

    public const MAX_WORD = 100;

    /** Bytes of the name that count in a position (names are at most 100 letters: this is rarely reached). */
    public const NAME_BYTES = 200;

    /** "<order digits>.<hex name>.<id>": see the class comment. */
    public static function position(string $order, string $name, int $id): string
    {
        return $order.'.'.bin2hex(substr(strtolower($name), 0, self::NAME_BYTES)).'.'.str_pad((string) $id, 10, '0', STR_PAD_LEFT);
    }

    /** Validation regex of a cursor with $digits order digits. */
    public static function cursorRule(int $digits): string
    {
        return '/^[0-9]{'.$digits.'}\.(?:[0-9a-f]{2}){0,'.self::NAME_BYTES.'}\.[0-9]{10}$/';
    }

    /** fold() of the pages: decomposed, without accents and other combining marks, in lower case. */
    public static function fold(?string $text): string
    {
        $nfd = Normalizer::normalize((string) $text, Normalizer::FORM_D);
        $plain = preg_replace('/\p{M}+/u', '', is_string($nfd) ? $nfd : (string) $text);

        return mb_strtolower(is_string($plain) ? $plain : (string) $text, 'UTF-8');
    }

    /**
     * The page after $after: rows (position => row) in position order, strictly after $after, that pass $keep, at most
     * $size; `more` is the position of the last one sent while a further row passes, null when none does.
     *
     * @template T
     *
     * @param  array<string, T>  $rows
     * @param  callable(T): bool  $keep
     * @return array{rows: list<T>, more: string|null}
     */
    public static function slice(array $rows, ?string $after, int $size, callable $keep): array
    {
        $positions = array_map('strval', array_keys($rows));
        usort($positions, 'strcmp');
        $out = [];
        $last = null;
        foreach ($positions as $position) {
            if ($after !== null && strcmp($position, $after) <= 0) {
                continue;
            }
            $row = $rows[$position];
            if (! $keep($row)) {
                continue;
            }
            if (count($out) === $size) {
                return ['rows' => $out, 'more' => $last];
            }
            $out[] = $row;
            $last = $position;
        }

        return ['rows' => $out, 'more' => null];
    }

    /**
     * The "Show more" cursor ($digits order digits); a crafted one is a 422.
     */
    public static function after(Request $request, int $digits): string
    {
        $data = $request->validate(['after' => ['required', 'string', 'max:1000', 'regex:'.self::cursorRule($digits)]]);

        return $data['after'];
    }

    /**
     * The search words of a "Show more" page: words[i][w] (folded by the browser, folded again here) and, per list in
     * $lists (name => code list for Codes), words[i][<name>] = the codes whose names contain the word, comma separated.
     *
     * @param  array<string, string>  $lists  request field => Codes list name
     * @return list<array{w: string, codes: array<string, list<string>>}>
     */
    public static function words(Request $request, array $lists): array
    {
        $rules = [
            'words' => ['nullable', 'array', 'max:'.self::MAX_WORDS],
            'words.*' => ['array:w,'.implode(',', array_keys($lists))],
            'words.*.w' => ['required', 'string', 'max:'.self::MAX_WORD],
        ];
        foreach (array_keys($lists) as $field) {
            $rules["words.*.$field"] = ['nullable', 'string', 'max:'.(self::MAX_CODES * 41)];
        }
        $data = $request->validate($rules);

        $words = [];
        foreach ($data['words'] ?? [] as $i => $word) {
            $w = trim(self::fold($word['w']));
            if ($w === '' || preg_match('/\s/u', $w)) {
                throw ValidationException::withMessages(["words.$i.w" => 'invalid']);
            }
            $codes = [];
            foreach ($lists as $field => $list) {
                $given = ($word[$field] ?? '') === '' ? [] : explode(',', $word[$field]);
                if (count($given) > self::MAX_CODES || array_diff($given, Codes::list($list)) !== []) {
                    throw ValidationException::withMessages(["words.$i.$field" => 'invalid']);
                }
                $codes[$field] = $given;
            }
            $words[] = ['w' => $w, 'codes' => $codes];
        }

        return $words;
    }

    /**
     * Every word is in $text (the profile's own texts, folded) or names one of its $codes (list => codes).
     *
     * @param  list<array{w: string, codes: array<string, list<string>>}>  $words
     * @param  array<string, list<string>>  $codes
     */
    public static function matchesWords(array $words, string $text, array $codes): bool
    {
        foreach ($words as $word) {
            if (str_contains($text, $word['w'])) {
                continue;
            }
            $named = false;
            foreach ($word['codes'] as $list => $wordCodes) {
                if ($wordCodes !== [] && array_intersect($codes[$list] ?? [], $wordCodes) !== []) {
                    $named = true;
                    break;
                }
            }
            if (! $named) {
                return false;
            }
        }

        return true;
    }

    /**
     * Counts per value over the whole directory (the filters' option lists), each row's values counted once, as
     * [value, count] pairs (a list: a value such as the licence "1" must stay a string in JSON).
     *
     * @param  iterable<mixed>  $rows
     * @param  callable(mixed): list<string|null>  $values
     * @return list<array{0: string, 1: int}>
     */
    public static function counts(iterable $rows, callable $values): array
    {
        $counts = [];
        foreach ($rows as $row) {
            foreach (array_unique(array_filter($values($row), fn ($v) => $v !== null && $v !== '')) as $value) {
                $counts[$value] = ($counts[$value] ?? 0) + 1;
            }
        }

        return array_map(fn ($value, int $count) => [(string) $value, $count], array_keys($counts), array_values($counts));
    }
}
