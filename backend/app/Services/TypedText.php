<?php

namespace App\Services;

/**
 * Text typed by members (player names, club names) made safe to show where the browser can't isolate it, such as the
 * options of a <select> (B138): invisible and direction-control characters are left out (a right-to-left override or a
 * typed pop-directional-isolate could turn the rest of the line around), and runs of spaces become one. Also used when
 * one-line texts are saved (sponsors' name and programme, B154; offers' city, league and requirement, trial days' title,
 * city and venue, account names, B155); free texts lose only the DIRECTION characters.
 * The set of cleanClubName (packages/shared/src/compareOffers.ts) and clubLabel (trainingRewards.ts), plus control
 * characters, interlinear annotation characters and tag characters (B143) and the other default-ignorable characters
 * (B156); not in those two yet (V1 of the Compare offers verification, 2026-12-22: they only show what the visitor typed,
 * in the visitor's own browser, and the checker reads the club name without them).
 */
class TypedText
{
    /**
     * Soft hyphen, joiners and marks, bidi embeddings / overrides / isolates, invisible operators, fillers, BOM (B138);
     * C0 and C1 control characters other than the separators below, interlinear annotation characters U+FFF9–U+FFFB and
     * tag characters U+E0000–U+E007F (B143: shown as boxes, or invisible). B156: every Unicode
     * Default_Ignorable_Code_Point, as the checkers (ScamSignals::normalizeText, offerChecker.ts) leave them out: also the
     * variation selectors U+FE00–U+FE0F and U+E0100–U+E01EF, U+FFF0–U+FFF8, the shorthand format controls
     * U+1BCA0–U+1BCA3, the musical format controls U+1D173–U+1D17A and the rest of U+E0000–U+E0FFF.
     */
    public const INVISIBLE = '/[\x{0000}-\x{0008}\x{000E}-\x{001B}\x{007F}-\x{0084}\x{0086}-\x{009F}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{FFF0}-\x{FFFB}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}]/u';

    /**
     * Spaces and the characters that end a line, paragraph or segment (tab, line feeds, U+001C–U+001F, U+0085, U+2028,
     * U+2029): one space, so the words stay apart. A paragraph separator left in a name would also end the isolation of
     * the name in the line (B143: U+001C turned an Arabic picker option's words around).
     */
    private const SPACES = '/[\s\x{001C}-\x{001F}\x{0085}\x{2028}\x{2029}]+/u';

    /**
     * B154: the characters that change the order a line is shown in without being seen: bidi embeddings, overrides and
     * isolates with their pops (U+202A–U+202E, U+2066–U+2069) and the direction marks (U+061C, U+200E, U+200F: between
     * words, they turn the words' order around in a right-to-left line). The checkers (ScamSignals, offerChecker.ts) drop
     * them before reading, so a sentence typed backwards after a right-to-left override passed them and read forwards on
     * the page.
     */
    public const DIRECTION = '/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public static function clean(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        $visible = preg_replace(self::INVISIBLE, '', $text) ?? '';

        return trim(preg_replace(self::SPACES, ' ', $visible) ?? '');
    }

    /**
     * B238: the C0 and C1 control characters other than the tab and the line and page breaks (U+000A–U+000D, U+0085), as
     * the checkers leave them out: U+0000 is drawn as nothing, so "se" + U+0000 + "nd" showed "send".
     */
    public const CONTROLS = '/[\x{0000}-\x{0008}\x{000E}-\x{001F}\x{007F}-\x{0084}\x{0086}-\x{009F}]/u';

    /**
     * A free text (several lines, a message, a post, a profile field) as stored and shown: the same letters in the order
     * the checkers read them (DIRECTION characters left out, B154; CONTROLS too, B238); line breaks, spaces and joiners
     * stay as typed.
     */
    public static function withoutDirectionControls(?string $text): string
    {
        return $text === null || $text === '' ? '' : (preg_replace([self::DIRECTION, self::CONTROLS], '', $text) ?? '');
    }
}
