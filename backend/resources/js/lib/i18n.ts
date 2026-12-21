import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import {
    DEFAULT_LOCALE,
    INTL_LOCALES,
    isLocale,
    loadCatalog,
    localeDir,
    translate,
    type Locale,
    type Messages,
    type TranslateParams,
} from '@shared/i18n';
import { useCallback, useEffect, useMemo, useSyncExternalStore } from 'react';

// Messages of the active locale (+ English and French fallbacks), loaded lazily per locale.
type State = { locale: Locale; catalog: Messages[] };

let state: State = { locale: DEFAULT_LOCALE, catalog: [] };
const listeners = new Set<() => void>();

const subscribe = (listener: () => void) => {
    listeners.add(listener);
    return () => listeners.delete(listener);
};

/** Loads a locale's messages and re-renders every component using useT(). */
export async function activateLocale(locale: Locale): Promise<void> {
    if (state.locale === locale && state.catalog.length) return;
    const catalog = await loadCatalog(locale);
    state = { locale, catalog };
    // The locale can change without a full page load (e.g. signing in as a user with another language).
    if (typeof document !== 'undefined') {
        document.documentElement.lang = locale;
        document.documentElement.dir = localeDir(locale);
    }
    listeners.forEach((l) => l());
}

/** Locale the server rendered the page in (<html lang>), used before the first render. */
export function initialLocale(): Locale {
    const lang = typeof document !== 'undefined' ? document.documentElement.lang : '';
    return isLocale(lang) ? lang : DEFAULT_LOCALE;
}

export type TFunction = (key: string, params?: TranslateParams) => string;

/**
 * const t = useT(); t('home.hello'); t('notifications.message_reply', { name: 'Awa' })
 * Plurals: t('talent.count.profiles', { count: 22 }) picks talent.count.profiles.one / .few / .many / .other for the
 * active language (Intl.PluralRules, see translate() in @shared/i18n); count must be a number.
 */
export function useT(): TFunction {
    const current = useSyncExternalStore(
        subscribe,
        () => state,
        () => state,
    );
    const { locale } = usePage<SharedData>().props;

    useEffect(() => {
        if (isLocale(locale) && locale !== current.locale) void activateLocale(locale);
    }, [locale, current.locale]);

    return useCallback((key: string, params?: TranslateParams) => translate(current.catalog, key, params, current.locale), [current]);
}

/**
 * Writing direction of the active language ('rtl' for Arabic). Radix menus, selects and toggle groups default to 'ltr'
 * whatever <html dir> says, so the ui wrappers pass this (B107). Reads the loaded language, no Inertia page needed.
 */
export function useDir(): 'ltr' | 'rtl' {
    const current = useSyncExternalStore(
        subscribe,
        () => state,
        () => state,
    );
    return localeDir(current.locale);
}

/** Active locale with its Intl tag, for numbers, dates and relative times. */
export function useLocale(): { locale: Locale; intl: string; number: (n: number) => string; percent: (n: number) => string } {
    const { locale } = usePage<SharedData>().props;
    const lc = isLocale(locale) ? locale : DEFAULT_LOCALE;
    return useMemo(() => {
        const intl = INTL_LOCALES[lc];
        const nf = new Intl.NumberFormat(intl);
        const pf = new Intl.NumberFormat(intl, { style: 'percent', maximumFractionDigits: 0 });
        return { locale: lc, intl, number: (n: number) => nf.format(n), percent: (n: number) => pf.format(n / 100) };
    }, [lc]);
}
