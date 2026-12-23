<?php

namespace App\Services;

/**
 * Text typed by members (player names, club names) made safe to show where the browser can't isolate it, such as the
 * options of a <select> (B138): invisible and direction-control characters are left out (a right-to-left override or a
 * typed pop-directional-isolate could turn the rest of the line around), and runs of spaces become one.
 * Same character set as cleanClubName (packages/shared/src/compareOffers.ts) and clubLabel (trainingRewards.ts).
 */
class TypedText
{
    /** Soft hyphen, joiners and marks, bidi embeddings / overrides / isolates, invisible operators, fillers, BOM. */
    public const INVISIBLE = '/[\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FEFF}\x{FFA0}]/u';

    public static function clean(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        $visible = preg_replace(self::INVISIBLE, '', $text) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $visible) ?? '');
    }
}
