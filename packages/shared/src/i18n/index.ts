// Translations shared by the web app and the Expo app.
// Locale files: ./locales/<lang>.json, flat readable dot keys ("nav.home", "home.hello"...).
// They are generated from the prototype by scripts/i18n/build-locales.mjs (hand-written keys are kept).

export const LOCALES = ['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as const;
export type Locale = (typeof LOCALES)[number];

export const DEFAULT_LOCALE: Locale = 'fr';

/** Endonyms shown in the language picker. */
export const LOCALE_NAMES: Record<Locale, string> = {
    fr: 'Français',
    en: 'English',
    es: 'Español',
    pt: 'Português',
    de: 'Deutsch',
    ru: 'Русский',
    zh: '中文',
    ar: 'العربية',
};

/** BCP 47 tags for Intl (dates, numbers, relative times). Arabic keeps Latin digits, like the prototype. */
export const INTL_LOCALES: Record<Locale, string> = {
    fr: 'fr-FR',
    en: 'en-GB',
    es: 'es-ES',
    pt: 'pt-PT',
    de: 'de-DE',
    ru: 'ru-RU',
    zh: 'zh-CN',
    ar: 'ar-u-nu-latn',
};

export const RTL_LOCALES: readonly Locale[] = ['ar'];

export const isLocale = (value: unknown): value is Locale => typeof value === 'string' && (LOCALES as readonly string[]).includes(value);

export const localeDir = (locale: Locale): 'rtl' | 'ltr' => (RTL_LOCALES.includes(locale) ? 'rtl' : 'ltr');

/** Fallback order for a missing key: the locale itself, then English, then French. */
export const fallbackChain = (locale: Locale): Locale[] => [...new Set<Locale>([locale, 'en', 'fr'])];

export type Messages = Record<string, string>;
export type TranslateParams = Record<string, string | number>;

// One explicit loader per file, so bundlers (Vite, Metro) split each locale into its own lazy chunk.
const loaders: Record<Locale, () => Promise<{ default: Messages }>> = {
    fr: () => import('./locales/fr.json'),
    en: () => import('./locales/en.json'),
    es: () => import('./locales/es.json'),
    pt: () => import('./locales/pt.json'),
    de: () => import('./locales/de.json'),
    ru: () => import('./locales/ru.json'),
    zh: () => import('./locales/zh.json'),
    ar: () => import('./locales/ar.json'),
};

const cache = new Map<Locale, Promise<Messages>>();

export function loadMessages(locale: Locale): Promise<Messages> {
    let p = cache.get(locale);
    if (!p) {
        p = loaders[locale]().then((m) => m.default);
        cache.set(locale, p);
    }
    return p;
}

/** Loads the message tables for a locale's fallback chain (only these files are fetched, not all 8). */
export async function loadCatalog(locale: Locale): Promise<Messages[]> {
    return Promise.all(fallbackChain(locale).map(loadMessages));
}

/** Replaces {name} placeholders. Unknown placeholders are left as they are. */
export function format(text: string, params?: TranslateParams): string {
    if (!params) return text;
    return text.replace(/\{(\w+)\}/g, (match, name: string) => (params[name] !== undefined ? String(params[name]) : match));
}

/** CLDR plural category of a number in a locale ("one", "few", "many", "other"...), "other" if Intl can't tell. */
export function pluralCategory(locale: Locale, count: number): string {
    try {
        return new Intl.PluralRules(INTL_LOCALES[locale]).select(count);
    } catch {
        return count === 1 ? 'one' : 'other';
    }
}

/**
 * Looks a key up in the tables (first hit wins) and fills its params; returns the key itself when nothing matches.
 *
 * Plurals: when the key itself has no text and params.count is a number, the form for that number is used:
 * `<key>.<category>` (Intl.PluralRules of the locale: zero, one, two, few, many, other), else `<key>.other`, in the
 * locale's table first, then the fallbacks. {count} is then written with the locale's number format.
 *   "talent.count.profiles.one": "{count} профиль", ".few": "{count} профиля", ".many": "{count} профилей", ".other": …
 *   t('talent.count.profiles', { count: 22 }) → "22 профиля"
 * A number count is written with the locale's number format in plain texts too ("Accounts found: 1 234"), so call
 * sites always pass the number itself, never a formatted string (packages/shared/src/i18n/plurals.test.ts).
 */
export function translate(catalog: readonly Messages[], key: string, params?: TranslateParams, locale: Locale = 'en'): string {
    const count = params?.count;
    const shown = typeof count === 'number' ? { ...params, count: new Intl.NumberFormat(INTL_LOCALES[locale]).format(count) } : params;
    for (const messages of catalog) {
        const text = messages[key];
        if (text !== undefined && text !== '') return format(text, shown);
    }
    if (typeof count === 'number') {
        const forms = [`${key}.${pluralCategory(locale, count)}`, `${key}.other`];
        for (const messages of catalog) {
            for (const form of forms) {
                const text = messages[form];
                if (text !== undefined && text !== '') return format(text, shown);
            }
        }
    }
    return key;
}

export { longDate, otherYear, shortDate } from './dates';

/** "10 min ago" style text in the given locale. */
export function relativeTime(date: Date | string, locale: Locale, now: Date = new Date()): string {
    const d = typeof date === 'string' ? new Date(date) : date;
    const seconds = Math.round((d.getTime() - now.getTime()) / 1000);
    const abs = Math.abs(seconds);
    const rtf = new Intl.RelativeTimeFormat(INTL_LOCALES[locale], { numeric: 'auto' });
    if (abs < 60) return rtf.format(0, 'second');
    if (abs < 3600) return rtf.format(Math.round(seconds / 60), 'minute');
    if (abs < 86400) return rtf.format(Math.round(seconds / 3600), 'hour');
    if (abs < 86400 * 7) return rtf.format(Math.round(seconds / 86400), 'day');
    return d.toLocaleDateString(INTL_LOCALES[locale], { day: 'numeric', month: 'short', year: 'numeric' });
}
