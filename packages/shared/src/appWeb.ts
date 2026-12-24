// Phone app part 2 (decisions.md 2026-12-24): the app shows the website's pages in WebViews. These helpers decide
// which address a page opens at, which links stay inside the app, and read the website's /app/badge answer.
// No URL class on purpose: React Native's URL polyfill lacks most getters, so addresses are split by hand.

/** Added to the WebView's User-Agent: the website then hides its own header and footer (APP MODE). */
export const APP_USER_AGENT_MARKER = 'ContactfootApp/1';

export interface UrlParts {
    /** "https://host" or "http://host:8510", lower case. */
    origin: string;
    /** "/ContactFoot/news" ("/" when empty). */
    path: string;
    /** "" or "?a=1". */
    query: string;
    /** "" or "#x". */
    hash: string;
}

/** Splits an http(s) address; anything else (mailto:, blob:, a relative path…) gives null. */
export function splitUrl(url: string): UrlParts | null {
    const m = /^(https?:\/\/[^/?#\s]+)([^?#\s]*)(\?[^#]*)?(#.*)?$/i.exec(url.trim());
    if (!m) return null;
    return { origin: m[1].toLowerCase(), path: m[2] || '/', query: m[3] ?? '', hash: m[4] ?? '' };
}

/** The address with its `lang` set to the app's language (other parameters and the #part kept). */
export function withLang(url: string, locale: string): string {
    const parts = splitUrl(url);
    if (!parts) return url;
    const kept = parts.query
        .replace(/^\?/, '')
        .split('&')
        .filter((p) => p !== '' && !/^lang(=|$)/i.test(p));
    kept.push(`lang=${encodeURIComponent(locale)}`);
    return `${parts.origin}${parts.path}?${kept.join('&')}${parts.hash}`;
}

/** "https://host/Sub/" or "https://host/Sub" -> "https://host/Sub" (no trailing slash). */
const trimBase = (base: string) => base.trim().replace(/\/+$/, '');

/** Path of the website's folder: "/ContactFoot" for "https://host/ContactFoot", "" at the domain root. */
function basePath(base: string): string | null {
    const parts = splitUrl(trimBase(base));
    if (!parts) return null;
    return parts.path === '/' ? '' : parts.path.replace(/\/+$/, '');
}

/** A website page in the app's language: sitePageUrl(base, '/news', 'fr') -> "https://…/ContactFoot/news?lang=fr". */
export function sitePageUrl(base: string, path: string, locale: string): string {
    const clean = path.startsWith('/') ? path : `/${path}`;
    return withLang(trimBase(base) + clean, locale);
}

/**
 * The page's path inside the website ("/news", "/" for its Home), or null when the address is not on the website
 * (another site, another folder of the same server, http instead of https…).
 */
export function sitePath(base: string, url: string): string | null {
    const site = splitUrl(trimBase(base));
    const target = splitUrl(url);
    const folder = basePath(base);
    if (!site || !target || folder === null || site.origin !== target.origin) return null;
    if (folder === '') return target.path;
    if (target.path === folder) return '/';
    if (!target.path.startsWith(`${folder}/`)) return null; // "/ContactFootX", "/other"
    return target.path.slice(folder.length) || '/';
}

/** The website's Home ("/" with or without "?lang=…"): the app shows its own Home there. */
export const isSiteHome = (base: string, url: string): boolean => sitePath(base, url) === '/';

/**
 * What the WebView does with an address it is asked to open:
 * - site: a website page, opened in the app;
 * - browser: another website, opened in the phone's browser;
 * - system: a phone, email, WhatsApp… link, handed to the phone;
 * - inside: about:blank, blob:, data: (part of the page itself), left to the WebView.
 */
export type LinkAction = 'site' | 'browser' | 'system' | 'inside';

export function linkAction(base: string, url: string): LinkAction {
    const trimmed = url.trim();
    if (/^(about|blob|data|javascript):/i.test(trimmed)) return 'inside';
    if (sitePath(base, trimmed) !== null) return 'site';
    if (/^https?:\/\//i.test(trimmed)) return 'browser';
    return 'system';
}

/**
 * The page of a list whose path matches the address best ("/news/12" -> "/news"; "/" only for the Home itself), or
 * null. Used to mark the current page in a tab's page list.
 */
export function bestPagePath(path: string, candidates: readonly string[]): string | null {
    let best: string | null = null;
    for (const c of candidates) {
        const hit = c === '/' ? path === '/' : path === c || path.startsWith(`${c}/`);
        if (hit && (best === null || c.length > best.length)) best = c;
    }
    return best;
}

/** The website's GET /app/badge answer: signed in or not, and the bell's and Messages' unread counts. */
export interface AppBadge {
    signedIn: boolean;
    bells: number;
    messages: number;
    /** The member's role, when the website sends it (it may not: then the app shows the guest's menu). */
    role: string | null;
}

const count = (v: unknown) => (typeof v === 'number' && Number.isFinite(v) && v > 0 ? Math.floor(v) : 0);

/** Reads the /app/badge JSON; anything else (an HTML page, a 404 body, null) gives null: no badge. */
export function parseBadge(data: unknown): AppBadge | null {
    if (!data || typeof data !== 'object' || Array.isArray(data)) return null;
    const d = data as Record<string, unknown>;
    if (typeof d.signed_in !== 'boolean') return null;
    const role = typeof d.role === 'string' && /^[a-z_]{1,30}$/.test(d.role) ? d.role : null;
    return d.signed_in
        ? { signedIn: true, bells: count(d.bells), messages: count(d.messages), role }
        : { signedIn: false, bells: 0, messages: 0, role: null };
}

/** Text of a badge: "" for none, "1"…"99", then "99+". */
export function badgeText(n: number): string {
    if (!Number.isFinite(n) || n < 1) return '';
    return n > 99 ? '99+' : String(Math.floor(n));
}
