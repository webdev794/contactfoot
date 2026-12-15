import { useLocale, useT } from '@/lib/i18n';
import { useMemo } from 'react';

/**
 * Translated labels for the codes stored in the database (packages/shared/src/codes):
 * positions, offer types, levels, continents (translation keys) and countries (Intl region names).
 */
export function useLabels() {
    const t = useT();
    const { intl } = useLocale();

    return useMemo(() => {
        let regions: Intl.DisplayNames | null = null;
        try {
            regions = new Intl.DisplayNames([intl], { type: 'region' });
        } catch {
            regions = null;
        }
        // A missing key comes back as the key itself: show the readable code instead of "positions.x_y".
        const label = (prefix: string, code: string | null | undefined) => {
            if (!code) return '';
            const key = `${prefix}.${code}`;
            const text = t(key);
            return text === key ? code.replace(/_/g, ' ') : text;
        };

        return {
            position: (code: string | null | undefined) => label('positions', code),
            offerType: (code: string | null | undefined) => label('offer_types', code),
            level: (code: string | null | undefined) => label('offer_levels', code),
            continent: (code: string | null | undefined) => label('continents', code),
            foot: (code: string | null | undefined) => label('strong_foot', code),
            plan: (code: string | null | undefined) => label('plans', code),
            country: (code: string | null | undefined) => {
                if (!code) return '';
                try {
                    return regions?.of(code) ?? code;
                } catch {
                    return code;
                }
            },
        };
    }, [t, intl]);
}
