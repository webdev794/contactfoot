<?php

namespace App\Services;

/**
 * Text typed by members (player names, club names) made safe to show where the browser can't isolate it, such as the
 * options of a <select> (B138): invisible and direction-control characters are left out (a right-to-left override or a
 * typed pop-directional-isolate could turn the rest of the line around), and runs of spaces become one.
 * The set of cleanClubName (packages/shared/src/compareOffers.ts) and clubLabel (trainingRewards.ts), plus control
 * characters, interlinear annotation characters and tag characters (B143; not in those two yet: V1 of the Compare
 * offers verification, 2026-12-22).
 */
class TypedText
{
    /**
     * Soft hyphen, joiners and marks, bidi embeddings / overrides / isolates, invisible operators, fillers, BOM (B138);
     * C0 and C1 control characters other than the separators below, interlinear annotation characters U+FFF9–U+FFFB and
     * tag characters U+E0000–U+E007F (B143: shown as boxes, or invisible).
     */
    public const INVISIBLE = '/[\x{0000}-\x{0008}\x{000E}-\x{001B}\x{007F}-\x{0084}\x{0086}-\x{009F}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FEFF}\x{FFA0}\x{FFF9}-\x{FFFB}\x{E0000}-\x{E007F}]/u';

    /**
     * Spaces and the characters that end a line, paragraph or segment (tab, line feeds, U+001C–U+001F, U+0085, U+2028,
     * U+2029): one space, so the words stay apart. A paragraph separator left in a name would also end the isolation of
     * the name in the line (B143: U+001C turned an Arabic picker option's words around).
     */
    private const SPACES = '/[\s\x{001C}-\x{001F}\x{0085}\x{2028}\x{2029}]+/u';

    public static function clean(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        $visible = preg_replace(self::INVISIBLE, '', $text) ?? '';

        return trim(preg_replace(self::SPACES, ' ', $visible) ?? '');
    }
}
