<?php

namespace App\Services;

/**
 * Server copy of the rule-based scam-signal checker in packages/shared/src/offerChecker.ts (checkMessage): the same
 * signals, for texts the server must flag for moderators (Network › Community posts). Not AI, not a guarantee.
 * Both are checked against packages/shared/src/offerChecker.fixtures.json: change both together.
 */
class ScamSignals
{
    /** Weights of the signals, in rule order (offerChecker.ts OFFER_CHECK_RULES). */
    public const WEIGHTS = [
        'asks_for_money' => 35,
        'guaranteed_visa' => 25,
        'guaranteed_contract' => 20,
        'private_contact' => 10,
        'urgency' => 10,
        'identity_documents' => 10,
    ];

    /** "(?![\p{L}])" = not followed by a letter, so "pay" does not match the French "pays" (country). */
    private const END = '(?![\p{L}])';

    private const CURRENCY = '(?:f\s?cfa|cfa|xof|xaf|francs?|fr|f|eur|euros?|€|usd|us\$|\$|dollars?|gbp|£|pounds?|livres?|mad|dirhams?|dh|ngn|naira|₦|ghs|cedis?|₵|kes|zar|rands?)';

    /** @return array<string, string> flag => PCRE pattern */
    private static function rules(): array
    {
        $e = self::END;
        $money = implode('|', [
            'frais', "pay(?:er|ez|é|ée|ement)$e", 'paiement', 'd[ée]p[ôo]t', 'cotisation', 'caution', 'f\s?cfa', "\\bcfa$e",
            "envoy(?:er|ez) (?:de l'argent|l'argent|\\d)",
            "\\bfees?$e", "\\bpay(?:ing|ment)?$e", 'deposit', 'send (?:money|\d)',
            'western\s?union', 'money\s?gram', 'ria money', 'mobile money', 'orange money', 'mtn\s?momo', "\\bmomo$e", 'm-?pesa',
            'airtel money', 'moov money', 'wave (?:money|mobile)', "(?:par|via|by|sur) wave$e",
        ]);

        return [
            'asks_for_money' => "/(?:$money)/iu",
            'guaranteed_visa' => '/visa (?:garanti|assuré)|guaranteed visa|visa guaranteed/iu',
            'guaranteed_contract' => '/contrat (?:garanti|assuré)|signature (?:garantie|assurée)|guaranteed (?:contract|signing)|contract guaranteed|100 ?%/iu',
            'private_contact' => '/whats\s?app|telegram|signal app|@gmail\.|@yahoo\.|@hotmail\.|@outlook\.|\bgmail\b|\byahoo\b|\bhotmail\b/iu',
            'urgency' => "/urgent|derni[eè]re chance|places limit[ée]es|avant (?:vendredi|lundi|mardi|mercredi|jeudi|samedi|dimanche|demain|ce soir)|aujourd'hui|imm[ée]diatement|last chance|limited (?:places|spots|seats)|by (?:monday|tuesday|wednesday|thursday|friday|saturday|sunday|tomorrow|tonight)|\\btoday\\b|right now|act now|immediately/iu",
            'identity_documents' => "/passeport|passport|carte d'identit[ée]|pi[eè]ce d'identit[ée]|\\bcni\\b|id card|identity card|copy of your id|national id/iu",
        ];
    }

    /**
     * Warning signs in a text (checkMessage): flags in rule order, score 0-100, level, and whether it gives a phone
     * number, an email address or a link.
     *
     * @return array{flags: list<string>, score: int, level: string, outsideContact: bool}
     */
    public static function check(string $text): array
    {
        // "Contactfoot passport" is the site's player profile, not an identity document.
        $clean = (string) preg_replace('/(?:contactfoot\s+passport|passeport\s+contactfoot)/iu', '', $text);
        $flags = [];
        $score = 0;
        foreach (self::rules() as $flag => $pattern) {
            if (preg_match($pattern, $clean)) {
                $flags[] = $flag;
                $score += self::WEIGHTS[$flag];
            }
        }
        $score = min(100, $score);

        return [
            'flags' => $flags,
            'score' => $score,
            'level' => $score >= 50 ? 'high' : ($score >= 20 ? 'medium' : 'low'),
            'outsideContact' => self::hasOutsideContact($clean),
        ];
    }

    /** The text gives a phone number, an email address or a link (offerChecker.ts hasOutsideContact). */
    public static function hasOutsideContact(string $text): bool
    {
        if (preg_match('/(?:https?:\/\/|www\.)\S+|[\w.+-]+@[\w-]+\.[\w.-]+/iu', $text)) {
            return true;
        }
        // Dates (2027-01-15, 15.01.2027, 15/01/2027) and seasons (2024-2025, 2024/25) are not phone numbers.
        $dates = '/(^|[^\d.+-])(?:\d{4}[-.\/]\d{1,2}[-.\/]\d{1,2}|\d{1,2}[-.\/]\d{1,2}[-.\/]\d{4}|(?:19|20)\d{2}\s?[-\/–]\s?(?:(?:19|20)\d{2}|\d{2}))(?![\d.-]?\d)/u';
        $clean = (string) preg_replace($dates, '$1 ', $text);
        preg_match_all('/\+?\d[\d\s().-]{6,}\d/u', $clean, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $byteOffset]) {
            if (strlen((string) preg_replace('/\D/', '', $run)) < 8) {
                continue;
            }
            $start = mb_strlen(substr($clean, 0, $byteOffset));
            $end = $start + mb_strlen($run);
            $before = mb_substr($clean, max(0, $start - 12), $start - max(0, $start - 12));
            $after = mb_substr($clean, $end, 12);
            if (! self::isAmount($run, $before, $after)) {
                return true;
            }
        }

        return false;
    }

    /** Amounts written in thousands with a currency next to them, or ending in "000", are not phone numbers (B62). */
    private static function isAmount(string $run, string $before, string $after): bool
    {
        if (! preg_match('/^[1-9]\d{0,2}(?:[\s.]\d{3})+(?:[.,]\d{1,2})?$/u', $run) || preg_match('/\+\s?$/u', $before)) {
            return false;
        }
        $currency = self::CURRENCY;

        return (bool) (preg_match("/^\\s?{$currency}(?![\\p{L}\\p{N}])/iu", $after)
            || preg_match("/(?:^|[^\\p{L}\\p{N}]){$currency}\\s?$/iu", $before)
            || preg_match('/\d[\s.]000$/u', $run));
    }
}
