import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { DEFAULT_LOCALE, INTL_LOCALES, isLocale, localeDir, translate, type Locale, type Messages, type TranslateParams } from '@shared/i18n';
import { useCallback, useEffect, useMemo, useSyncExternalStore } from 'react';

// Messages of the active locale (+ English and French fallbacks), loaded lazily per locale: ONE chunk per language,
// [its own texts, English for the keys it lacks, French for the keys both lack], built from the shared locale files by
// the localeCatalogs() plugin in vite.config.js (decisions.md 2026-12-30 "Offers board under 3 s on 3G"). The page's
// own language is also preloaded by app.blade.php, next to app.js.
const catalogFiles = import.meta.glob<Messages[]>('../../../../packages/shared/src/i18n/locales/*.json', { import: 'default' });
const catalogs = new Map<Locale, Promise<Messages[]>>();

function loadCatalog(locale: Locale): Promise<Messages[]> {
    let p = catalogs.get(locale);
    if (!p) {
        const file = Object.keys(catalogFiles).find((f) => f.endsWith(`/${locale}.json`));
        p = file ? catalogFiles[file]() : Promise.resolve([]);
        p.catch(() => catalogs.delete(locale));
        catalogs.set(locale, p);
    }
    return p;
}

// Chinese texts use Noto Sans SC from Google Fonts (about 100 slices, too many to keep on our host): its stylesheet
// is added only once a page is shown in Chinese, and never blocks the first paint (font-display: swap). The other
// languages' fonts are self-hosted (resources/css/fonts.css).
const ZH_FONT_CSS = 'https://fonts.googleapis.com/css2?family=Noto+Sans+SC:wght@400;600;800&display=swap';
function loadLocaleFont(locale: Locale): void {
    if (locale !== 'zh' || typeof document === 'undefined' || document.getElementById('font-zh')) return;
    const link = Object.assign(document.createElement('link'), { id: 'font-zh', rel: 'stylesheet', href: ZH_FONT_CSS });
    document.head.appendChild(link);
}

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
        loadLocaleFont(locale);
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
