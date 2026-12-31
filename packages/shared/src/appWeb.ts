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

/** The parameters of a query ("?a=1&lang=fr") without the app's `lang`: ["a=1"]. */
function paramsWithoutLang(query: string): string[] {
    return query
        .replace(/^\?/, '')
        .split('&')
        .filter((p) => p !== '' && !/^lang(=|$)/i.test(p));
}

/** The address with its `lang` set to the app's language (other parameters and the #part kept). */
export function withLang(url: string, locale: string): string {
    const parts = splitUrl(url);
    if (!parts) return url;
    const kept = paramsWithoutLang(parts.query);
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

// ---------------------------------------------------------------------------------------------------------------------
// Phone app part 3 (decisions.md 2026-12-28): pages saved for offline reading (Android) and clearing them.

/** Where a WebView takes its pages: the network, or (Android, no network) the copy saved when the page was opened. */
export type PageSource = 'network' | 'saved';

/** A WebView's offline state. `failed`: nothing to show (no network and no saved copy): the offline panel. */
export interface OfflineView {
    source: PageSource;
    failed: boolean;
}

export const ONLINE_VIEW: OfflineView = { source: 'network', failed: false };

/**
 * - load-error: the page could not be loaded (no network, the site unreachable);
 * - loaded: a page was shown;
 * - retry: the member tapped "Try again";
 * - back-online: the app reached the website again after failing to (its /app/badge call).
 */
export type OfflineEvent = 'load-error' | 'loaded' | 'retry' | 'back-online';

/**
 * Android WebView cache mode: the saved copy, even an old one, only while offline; normal loading otherwise (the
 * network, with the usual cache rules).
 */
export function webCacheMode(source: PageSource): 'LOAD_DEFAULT' | 'LOAD_CACHE_ELSE_NETWORK' {
    return source === 'saved' ? 'LOAD_CACHE_ELSE_NETWORK' : 'LOAD_DEFAULT';
}

/**
 * The next offline state, and whether the page must be opened again (`reopen`, with the new state's cache mode).
 * `savedCopies`: the phone can show saved copies (Android). A failed load first tries the saved copy; when that fails
 * too (a page never opened, or opened only through a link inside a page), the offline panel shows. "Try again" and
 * the network coming back open the page normally again.
 */
export function nextOfflineView(
    view: OfflineView,
    event: OfflineEvent,
    savedCopies: boolean,
): { view: OfflineView; reopen: boolean } {
    switch (event) {
        case 'load-error':
            if (view.source === 'network' && savedCopies) return { view: { source: 'saved', failed: false }, reopen: true };
            return { view: { source: view.source, failed: true }, reopen: false };
        case 'loaded':
            return { view: view.failed ? { source: view.source, failed: false } : view, reopen: false };
        case 'retry':
            return { view: ONLINE_VIEW, reopen: true };
        case 'back-online':
            return view.source === 'saved' || view.failed ? { view: ONLINE_VIEW, reopen: true } : { view, reopen: false };
    }
}

/** The thin bar "You are offline: saved copy" shows while a saved copy is on screen. */
export const showsSavedCopyBar = (view: OfflineView): boolean => view.source === 'saved' && !view.failed;

/**
 * What the app does with the WebViews' saved pages and cookies after a /app/badge answer:
 * - remember: a member is signed in (kept on the phone, so a restart still knows member pages may be saved);
 * - clear: a member was signed in on this phone and the website now says nobody is (sign-out, deleted account, ended
 *   session): saved pages, cookies and page histories are cleared, so the next person never sees them;
 * - none: nothing to do (no answer, e.g. offline: never clear on a guess).
 */
export type MemberDataStep = 'remember' | 'clear' | 'none';

export function memberDataStep(memberWasSignedIn: boolean, badge: AppBadge | null): MemberDataStep {
    if (!badge) return 'none';
    if (badge.signedIn) return memberWasSignedIn ? 'none' : 'remember';
    return memberWasSignedIn ? 'clear' : 'none';
}

// ---------------------------------------------------------------------------------------------------------------------
// Phone app part 5 (decisions.md 2026-12-28): sharing a page, Contactfoot links opened in the app, and saving for
// offline the pages reached through links inside a page.

/**
 * The address inside the website without the app's own parameter (`lang`): "/news/12?x=1#top" ("/" for the Home), or
 * null when the address is not on the website.
 */
export function siteRelative(base: string, url: string): string | null {
    const path = sitePath(base, url);
    const parts = splitUrl(url);
    if (path === null || !parts) return null;
    const kept = paramsWithoutLang(parts.query);
    return path + (kept.length ? `?${kept.join('&')}` : '') + parts.hash;
}

/** The website's public address of a page: publicPageUrl("https://host/ContactFoot", "/news/12") -> "https://host/ContactFoot/news/12". */
export const publicPageUrl = (base: string, relative: string): string =>
    trimBase(base) + (relative.startsWith('/') ? relative : `/${relative}`);

/**
 * A website address handed to the app in a route parameter ("/news/12?x=1"), or null when it is not one: it must start
 * with one "/" (not "//", another host), with no spaces, backslashes or control characters, at most 2,000 characters.
 */
export function safeSitePath(value: unknown): string | null {
    if (typeof value !== 'string' || value.length > 2000) return null;
    if (!/^\/(?!\/)[^\s\\]*$/.test(value)) return null;
    for (const ch of value) {
        const code = ch.charCodeAt(0);
        if (code < 0x20 || code === 0x7f) return null;
    }
    return value;
}

/**
 * Website addresses that are not pages (the app's own calls, the bell's JSON feed, downloads, videos, searches made by
 * a page): never loaded in the background to be saved.
 */
export const NOT_SAVED_PATHS: readonly string[] = [
    '/app/badge',
    '/notifications',
    '/account/export',
    '/media',
    '/logout',
    '/api',
    '/messages/unread',
    '/protect/agents',
    '/storage',
    '/build',
    '/_deploy',
];

const underPath = (path: string, prefix: string) => path === prefix || path.startsWith(`${prefix}/`);

/** The longest a WebView remembers the pages it saved in the background (then the oldest are forgotten). */
export const MAX_SAVED_IN_BACKGROUND = 50;

/**
 * The address to load once in the background so that a page reached through a link inside a page (the website
 * changed the address without loading the page: `url`) has a saved copy for offline, or null: not on the website,
 * the website's Home (the app's own screen), not a page (NOT_SAVED_PATHS), the page loaded in full (`documentUrl`), or
 * already saved by this WebView (`saved`). The address is the one the app opens again offline: in the app's language.
 * `afterVisit` (B269): the page was changed by a request of the website (a sign-in, a form sent): saved again even when
 * it is the page loaded in full or was saved before, as the copy saved before is older than what the page shows now.
 */
export function pageToSave(
    base: string,
    documentUrl: string,
    url: string,
    locale: string,
    saved: ReadonlySet<string>,
    afterVisit = false,
): string | null {
    const path = sitePath(base, url);
    const relative = siteRelative(base, url);
    if (path === null || relative === null || path === '/') return null;
    if (NOT_SAVED_PATHS.some((p) => underPath(path, p))) return null;
    const noHash = (r: string) => r.replace(/#.*$/, '');
    const target = sitePageUrl(base, noHash(relative), locale);
    if (afterVisit) return target;
    const documentRelative = siteRelative(base, documentUrl);
    if (documentRelative !== null && sitePageUrl(base, noHash(documentRelative), locale) === target) return null;
    return saved.has(target) ? null : target;
}


// ---------------------------------------------------------------------------------------------------------------------
// B269 (decisions.md 2026-12-29): pages opened before must reopen their saved copy offline. Three causes were found:
// 1. the website's own requests (Inertia: a sign-in, a form sent and its redirect back, a reload) ask for the page's
//    address with the X-Inertia header; Chromium's cache then replaced the saved page with that JSON answer (the page
//    answers `Vary: X-Inertia`), which an offline page load can't use: the app's bridge now marks these requests so
//    that Chromium neither reads nor writes its cache for them (INERTIA_NO_CACHE_HEADER);
// 2. a page changed by the website's own request (signed in on My passport's panel) kept the copy saved before (the
//    guest's sign-in panel): such a page is saved again in the background (pageToSave `afterVisit`);
// 3. going offline makes /app/badge fail, which read as "signed out" and reloaded every WebView without network: the
//    page on screen then failed even with a saved copy (memberReload: no answer is no change); and a page chosen again
//    while a saved copy shows was reloaded (a reload asks the network): it now opens again from the saved copy
//    (choosePage, below).

/**
 * Added by the app to the website's own requests (X-Inertia): Chromium skips its cache for a request carrying
 * If-Unmodified-Since (no read, no write), so the page saved for offline is not replaced by a JSON answer. A date far
 * in the future: the condition is always met (a server that checks it never answers 412), and Laravel ignores it.
 */
export const INERTIA_NO_CACHE_HEADER: readonly [string, string] = ['If-Unmodified-Since', 'Fri, 31 Dec 9999 23:59:59 GMT'];

/** A page saved again after the website's own request is not saved again before this long (the same address). */
export const RESAVE_GAP_MS = 30_000;

/** Whether a page saved again after a request of the website (`lastAt`, or never) may be saved again now. */
export const resaveDue = (lastAt: number | undefined, now: number): boolean =>
    lastAt === undefined || now - lastAt >= RESAVE_GAP_MS || now < lastAt;

/**
 * Whether a WebView loads its page again after an /app/badge answer (`badge`; null: no answer, e.g. offline), given
 * the last signed-in state answered (`known`; null: none yet) and the WebView's offline state. Only a real change
 * (signed in, or signed out) reloads, and only while the page comes from the network: a saved copy or the offline panel
 * loads again when the website answers (`back-online`).
 */
export function memberReload(
    known: boolean | null,
    badge: AppBadge | null,
    view: OfflineView,
): { known: boolean | null; reload: boolean } {
    if (!badge) return { known, reload: false };
    const now = badge.signedIn;
    if (known === null || known === now) return { known: now, reload: false };
    return { known: now, reload: view.source === 'network' && !view.failed };
}

// ---------------------------------------------------------------------------------------------------------------------
// B269 again (phone check 2026-12-30, APK preview 6): offline, the first page chosen in each tab showed the panel, the
// next one its saved copy. Every page that failed had first been asked from the network (the WebView still in normal
// cache mode: the app did not know yet it was offline), then opened again in a new WebView in cache mode; every page
// that worked was loaded by a WebView already in cache mode. The app now knows it is offline before a page is chosen
// (the phone's network, lib/network.ts; or no answer to the app's last call) and loads the page straight from its saved
// copy in the WebView on screen; a page that still fails from its saved copy in a new WebView is asked once more there.

/**
 * What the app does with a page chosen in a tab's list (or chosen again):
 * - load: another address: the WebView loads it (a new source; a new cache mode goes in the same update, before the
 *   load);
 * - reload: the address on screen (or the one that failed) again, in the cache mode the WebView already has (Android's
 *   reload reads the saved copy in cache mode);
 * - reopen: the address on screen again while the cache mode changes now: a new WebView, which has its cache mode
 *   before its first load (a WebView does not load its own address again from a new source).
 */
export type ChoiceAction = 'load' | 'reload' | 'reopen';

/**
 * The offline state a chosen page opens with, and how. `same`: the address chosen is the one on screen (shown or
 * failed); `offline`: the app knows Contactfoot can't be reached now; `savedCopies`: the phone has saved copies
 * (Android). Offline known, the page opens from its saved copy at once, never first from the network; the panel goes.
 * Not offline, the source stays (a saved copy shown stays until the website answers again: `back-online`).
 */
export function choosePage(
    view: OfflineView,
    opts: { same: boolean; offline: boolean; savedCopies: boolean },
): { view: OfflineView; action: ChoiceAction } {
    const source: PageSource = opts.savedCopies && opts.offline ? 'saved' : view.source;
    const next: OfflineView = { source, failed: false };
    if (!opts.same) return { view: next, action: 'load' };
    return { view: next, action: source === view.source ? 'reload' : 'reopen' };
}

/** A WebView made to show a saved copy whose first load failed asks it once more after this long (a reload). */
export const SAVED_RETRY_MS = 300;

/**
 * An address for the app's diagnostics log (CF-OFFLINE lines, read with adb logcat during phone checks), without
 * personal data: the path inside the website with only its first part kept as is (a page name such as "coaches";
 * ids, tokens and names after it become ":x"), `lang` and only the names of the other parameters. Another site:
 * "(other)".
 */
export function logAddress(base: string, url: string): string {
    const path = sitePath(base, url);
    const parts = splitUrl(url);
    if (path === null || !parts) return '(other)';
    const segments = path
        .split('/')
        .filter((s) => s !== '')
        .map((s, i) => (i === 0 && /^[a-z][a-z-]{0,30}$/.test(s) ? s : ':x'));
    const params = parts.query
        .replace(/^\?/, '')
        .split('&')
        .filter((p) => p !== '')
        .map((p) => {
            const [name, value = ''] = p.split('=');
            if (/^lang$/i.test(name)) return `lang=${/^[a-z]{2}$/i.test(value) ? value : ':x'}`;
            return /^[a-z_]{1,20}$/i.test(name) ? name : ':x';
        });
    return `/${segments.join('/')}${params.length ? `?${params.join('&')}` : ''}`;
}
