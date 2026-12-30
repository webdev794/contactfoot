// Phone app (mobile/) look and offline rules, kept here so node --test checks them (appUi.test.ts): the website's
// fonts by language and weight, the bottom tab bar's size (B249), the Home numbers kept on the phone for when there is
// no network, and the guard against restarting the app again and again for a layout direction (no imports).

export type FontRole = "sans" | "display";
export type FontWeight = "400" | "500" | "600" | "700" | "800";

/**
 * The website's fonts bundled in the app (mobile/src/lib/fonts.ts loads these files from @expo-google-fonts): Barlow
 * for text and Barlow Condensed for headings, in the weights the screens use. Each weight is its own family on phones
 * (Android cannot pick a weight inside a loaded font).
 */
export const APP_FONT_FAMILIES: Record<
  FontRole,
  Partial<Record<FontWeight, string>>
> = {
  sans: {
    "400": "Barlow_400Regular",
    "600": "Barlow_600SemiBold",
    "700": "Barlow_700Bold",
  },
  display: {
    "600": "BarlowCondensed_600SemiBold",
    "800": "BarlowCondensed_800ExtraBold",
  },
};

/**
 * Languages Barlow has no letters for (Cyrillic, Chinese, Arabic): they keep the phone's own font (Noto on Android,
 * as the website's Noto fallback), so a word is never drawn half in one font and half in another.
 */
export const SYSTEM_FONT_LOCALES: readonly string[] = ["ru", "zh", "ar"];

/** The nearest weight in the list (a tie goes to the heavier one). */
export function nearestWeight(
  available: readonly FontWeight[],
  weight: FontWeight,
): FontWeight {
  const want = Number(weight);
  let best = available[0] ?? weight;
  for (const w of available) {
    const d = Math.abs(Number(w) - want);
    const bestD = Math.abs(Number(best) - want);
    if (d < bestD || (d === bestD && Number(w) > Number(best))) best = w;
  }
  return best;
}

export interface AppFontStyle {
  fontFamily?: string;
  fontWeight: FontWeight;
}

/**
 * Text style of a role and weight on a phone. With the fonts loaded and a Latin-script language: the Barlow family of
 * the nearest bundled weight, with the weight left at 400 (the family file is already that weight; a second weight
 * would be drawn fake-bold). Otherwise (fonts not loaded, Russian, Chinese, Arabic): the system font in that weight.
 */
export function appFontStyle(
  locale: string,
  role: FontRole,
  weight: FontWeight,
  loaded: boolean,
): AppFontStyle {
  if (!loaded || SYSTEM_FONT_LOCALES.includes(locale))
    return { fontWeight: weight };
  const families = APP_FONT_FAMILIES[role];
  const w = nearestWeight(Object.keys(families) as FontWeight[], weight);
  return { fontFamily: families[w], fontWeight: "400" };
}

/**
 * The bottom tab bar (B249: the labels were cut at the bottom, a 10 px box for 14 px text). The tab items of
 * React Navigation take a 5 px padding above and below and a 28 px box for the icon; the bar has a 1 px top line.
 * The label gets its own line height, and the bar grows with the phone's text size up to maxFontScale.
 */
export const TAB_BAR = {
  labelFontSize: 11,
  labelLineHeight: 14,
  iconBox: 28,
  itemPadding: 5,
  border: 1,
  height: 56,
  maxFontScale: 1.4,
} as const;

/** Height of the tab bar for the phone's text size (fontScale) and the bottom safe area (home indicator). */
export function tabBarHeight(bottomInset: number, fontScale = 1): number {
  const scale = Math.min(
    Math.max(Number.isFinite(fontScale) ? fontScale : 1, 1),
    TAB_BAR.maxFontScale,
  );
  const inset =
    Number.isFinite(bottomInset) && bottomInset > 0 ? bottomInset : 0;
  return (
    Math.ceil(TAB_BAR.height + TAB_BAR.labelLineHeight * (scale - 1)) + inset
  );
}

/**
 * Barlow Regular advance widths (em) of the letters of the tab labels in fr, en, es, pt and de (measured from the
 * bundled font file, side bearings included: a little wider than the text as drawn).
 */
// prettier-ignore
const BARLOW_WIDTHS: Readonly<Record<string, number>> = {
  a: 0.51, b: 0.55, c: 0.52, d: 0.55, e: 0.53, f: 0.36, g: 0.53, h: 0.54, i: 0.25, j: 0.25, k: 0.5, l: 0.23,
  m: 0.83, n: 0.54, o: 0.54, p: 0.55, q: 0.55, r: 0.36, s: 0.48, t: 0.36, u: 0.54, v: 0.48, w: 0.72, x: 0.48,
  y: 0.46, z: 0.45, A: 0.61, B: 0.63, C: 0.61, D: 0.62, E: 0.61, F: 0.57, G: 0.61, H: 0.65, I: 0.26, J: 0.58,
  K: 0.61, L: 0.57, M: 0.72, N: 0.68, O: 0.62, P: 0.59, Q: 0.58, R: 0.61, S: 0.58, T: 0.57, U: 0.65, V: 0.59,
  W: 0.88, X: 0.59, Y: 0.57, Z: 0.55, "é": 0.53, "è": 0.53, "ê": 0.53, "à": 0.51, "â": 0.51, "á": 0.51,
  "í": 0.21, "î": 0.21, "ó": 0.54, "ô": 0.54, "ú": 0.54, "ü": 0.54, "ç": 0.52, "ñ": 0.54, "ã": 0.51,
  "õ": 0.54, " ": 0.2,
};

/**
 * Width of a label in em: Barlow's own widths for its letters, else a wide guess for the phone's font (Roboto or
 * Noto: Cyrillic, Arabic, Chinese, or Latin before the brand fonts load).
 */
export function labelWidthEm(label: string, barlow: boolean): number {
  let width = 0;
  for (const ch of label) {
    const known = barlow ? BARLOW_WIDTHS[ch] : undefined;
    if (known !== undefined) width += known;
    else if (/\s/u.test(ch)) width += 0.25;
    else if (/[\u2E80-\u9FFF\uAC00-\uD7AF\uF900-\uFAFF\uFF00-\uFFEF]/u.test(ch))
      width += 1;
    else if (/[\u0600-\u06FF\u0750-\u077F\uFB50-\uFDFF\uFE70-\uFEFF]/u.test(ch))
      width += 0.68;
    else if (/[A-ZА-ЯЁ]/u.test(ch)) width += 0.72;
    else width += 0.58;
  }
  return width;
}

/** The smallest tab label size (px) the bar shrinks to; a label still too wide then ends with "…". */
export const TAB_LABEL_MIN_SIZE = 9;

/**
 * B253: one label size for the whole tab bar, so that the longest label fits in its tab ("Opportunities" was cut on
 * a 360 dp wide phone). The phone's text size (fontScale, up to TAB_BAR.maxFontScale) is counted here, so the label
 * must not scale again. A tab is the screen's width shared by the tabs, less the item's padding and 1 px a side.
 */
export function tabLabelFont(
  labels: readonly string[],
  screenWidth: number,
  fontScale = 1,
  barlow = true,
): { fontSize: number; lineHeight: number } {
  const scale = Math.min(
    Number.isFinite(fontScale) && fontScale > 0 ? fontScale : 1,
    TAB_BAR.maxFontScale,
  );
  let size = TAB_BAR.labelFontSize * scale;
  const tab =
    Number.isFinite(screenWidth) && screenWidth > 0 && labels.length > 0
      ? screenWidth / labels.length - 2 * TAB_BAR.itemPadding - 2
      : Number.POSITIVE_INFINITY;
  for (const label of labels) {
    const em = labelWidthEm(label, barlow);
    if (em > 0) size = Math.min(size, tab / em);
  }
  size = Math.max(TAB_LABEL_MIN_SIZE, Math.floor(size * 4) / 4);
  return {
    fontSize: size,
    lineHeight: Math.ceil(
      (size * TAB_BAR.labelLineHeight) / TAB_BAR.labelFontSize,
    ),
  };
}

/** The website Home's three numbers. */
export interface HomeNumbers {
  open_offers: number;
  countries_covered: number;
  new_today: number;
}

/** The last Home numbers the app got, kept on the phone with the time they arrived. */
export interface SavedHomeNumbers {
  stats: HomeNumbers;
  savedAt: string;
}

const HOME_KEYS: readonly (keyof HomeNumbers)[] = [
  "open_offers",
  "countries_covered",
  "new_today",
];

/** The text saved on the phone for these numbers. */
export function homeNumbersToSave(
  stats: HomeNumbers,
  now: Date = new Date(),
): string {
  return JSON.stringify({ stats, savedAt: now.toISOString() });
}

/**
 * The saved numbers, or null when there are none or the text is not what the app saved (whole numbers from 0, a
 * valid date that is not later than now plus a day: a phone clock set back must not hide them).
 */
export function readSavedHomeNumbers(
  raw: string | null | undefined,
  now: Date = new Date(),
): SavedHomeNumbers | null {
  if (!raw) return null;
  let data: unknown;
  try {
    data = JSON.parse(raw);
  } catch {
    return null;
  }
  if (!data || typeof data !== "object") return null;
  const { stats, savedAt } = data as { stats?: unknown; savedAt?: unknown };
  if (!stats || typeof stats !== "object" || typeof savedAt !== "string")
    return null;
  const when = new Date(savedAt);
  if (
    Number.isNaN(when.getTime()) ||
    when.getTime() > now.getTime() + 86_400_000
  )
    return null;
  const out = {} as HomeNumbers;
  for (const key of HOME_KEYS) {
    const v = (stats as Record<string, unknown>)[key];
    if (typeof v !== "number" || !Number.isInteger(v) || v < 0) return null;
    out[key] = v;
  }
  return { stats: out, savedAt: when.toISOString() };
}

/**
 * Restart for a new layout direction (to or from Arabic) by itself, unless the app already restarted for it in the
 * last minute: then the direction did not change after a restart, and the member is asked to close and reopen the app
 * instead of the app restarting again and again.
 */
export const RESTART_GUARD_MS = 60_000;

export function mayRestartForDirection(
  lastRestart: string | null | undefined,
  now: Date = new Date(),
): boolean {
  if (!lastRestart) return true;
  const t = new Date(lastRestart).getTime();
  if (Number.isNaN(t)) return true;
  return now.getTime() - t >= RESTART_GUARD_MS || t > now.getTime();
}

/**
 * Why a page or the Home numbers could not be loaded (phone app part 4): "offline" only when the phone itself has no
 * network ("Contactfoot could not be reached. Check your connection…", app.load_error); "unavailable" when the phone
 * is online but Contactfoot answered with an error (404, 500…) or not at all (timeout, server unreachable):
 * "Contactfoot is not available right now. Try again in a few minutes." (app.unavailable).
 */
export type LoadProblem = "offline" | "unavailable";

/** The phone's network as expo-network reports it (null / undefined: not known). */
export interface PhoneNetwork {
  isConnected?: boolean | null;
  isInternetReachable?: boolean | null;
}

/**
 * answered: the website sent an answer (any HTTP status), so the network works. Without an answer, the phone's
 * network decides: not connected, or connected without internet (Android: not validated) = offline; connected =
 * the website is the problem; not known = offline (the old text: the app can't tell).
 */
export function loadProblem(
  answered: boolean,
  network: PhoneNetwork | null | undefined,
): LoadProblem {
  if (answered) return "unavailable";
  if (!network) return "offline";
  if (network.isConnected === false || network.isInternetReachable === false)
    return "offline";
  return network.isConnected === true ? "unavailable" : "offline";
}

/** The panel's text (with "Try again") for each problem. */
export const LOAD_PROBLEM_TEXT: Record<LoadProblem, string> = {
  offline: "app.load_error",
  unavailable: "app.unavailable",
};

/** The thin bar's text above a saved copy of the page (Android) for each problem. */
export const SAVED_COPY_TEXT: Record<LoadProblem, string> = {
  offline: "app.offline_saved",
  unavailable: "app.unavailable_saved",
};

/**
 * A page answer the app covers with the "not available" panel: the server's errors (500–599: a crash, the host's
 * maintenance or overload pages, untranslated). The website's own pages for 4xx (403, 404, 419, 429) show as they are.
 */
export const isServerError = (status: number): boolean =>
  Number.isInteger(status) && status >= 500 && status <= 599;

/**
 * Lighter on 2 GB phones (phone app part 4): every website page in the app is a WebView (Opportunities, My space,
 * Network, the Menu's pages), and each one alive keeps a page in memory. At most MAX_LIVE_WEBVIEWS stay alive: the
 * one on screen (focused) and the one used just before it; the others are released (no WebView) and open again at
 * the same address when the member comes back (a reload). A memory warning keeps only the one on screen.
 */
export const MAX_LIVE_WEBVIEWS = 2;

export interface WebViewPool {
  /** Every WebView screen still mounted, the most recently on screen first. */
  order: readonly string[];
  /** The ones that may keep their WebView. */
  live: readonly string[];
  /** The one on screen (null: a screen without a WebView, as Home or the Menu). */
  focused: string | null;
}

export const EMPTY_POOL: WebViewPool = { order: [], live: [], focused: null };

/**
 * A WebView screen comes on screen: it is alive (opened again if it was released), with the most recent of the
 * others that are still alive, up to the limit. A released one is never revived without being on screen.
 */
export function poolFocus(
  pool: WebViewPool,
  id: string,
  max: number = MAX_LIVE_WEBVIEWS,
): WebViewPool {
  const order = [id, ...pool.order.filter((x) => x !== id)];
  const live = [
    id,
    ...order.filter((x) => x !== id && pool.live.includes(x)),
  ].slice(0, Math.max(1, max));
  return { order, live, focused: id };
}

/** The screen leaves the screen (another tab, a page above it, Home): it stays alive for now. */
export function poolBlur(pool: WebViewPool, id: string): WebViewPool {
  return pool.focused === id ? { ...pool, focused: null } : pool;
}

/** The screen is closed (a Menu page goes back): forgotten. */
export function poolRemove(pool: WebViewPool, id: string): WebViewPool {
  if (!pool.order.includes(id)) return pool;
  return {
    order: pool.order.filter((x) => x !== id),
    live: pool.live.filter((x) => x !== id),
    focused: pool.focused === id ? null : pool.focused,
  };
}

/** A memory warning (or a page's process killed by the system): only the one on screen keeps its WebView. */
export function poolTrim(pool: WebViewPool): WebViewPool {
  return {
    ...pool,
    live:
      pool.focused && pool.live.includes(pool.focused) ? [pool.focused] : [],
  };
}

/** Whether a WebView screen may keep its WebView (a screen not known yet: alive until the pool says otherwise). */
export const isLive = (pool: WebViewPool, id: string): boolean =>
  !pool.order.includes(id) || pool.live.includes(id);

// ---------------------------------------------------------------------------------------------------------------------
// Phone app part 5 (decisions.md 2026-12-28): the Share button in the header, and where a Contactfoot link tapped in
// WhatsApp, SMS or the browser opens in the app.

/**
 * Website pages that show the Share button (with the pages under them, e.g. "/news/12"): pages anyone can open and that
 * mean the same to a friend (offers, trial days, news, the network's lists, the public tools, plans, help pages).
 */
export const SHARE_PAGE_PATHS: readonly string[] = [
  "/",
  "/opportunities",
  "/training",
  "/scholarships",
  "/protect",
  "/agents",
  "/coaches",
  "/clubs",
  "/photographers",
  "/community",
  "/sponsors",
  "/news",
  "/trial-days",
  "/womens-football",
  "/compare-players",
  "/free-agents",
  "/compare-offers",
  "/training-rewards",
  "/plans",
  "/privacy",
  "/account-deletion",
  // B266: the public player card (/card/{token}), made to be sent to clubs and friends.
  "/card",
  // The public Coach CV (/cv/{token}, decisions.md 2026-12-30), shared like the player card.
  "/cv",
];

/**
 * Website menu pages with no Share button: the member's own pages that need sign-in (My passport, My career, Video
 * studio, Virtual trials, Messages, My posted offers, Administration, My estimated value). Sign-in, sign-up,
 * Settings, Notifications and every address not listed in SHARE_PAGE_PATHS have none either.
 */
export const SHARE_HIDDEN_PAGE_PATHS: readonly string[] = [
  "/passport",
  "/career",
  "/video-studio",
  "/virtual-trials",
  "/messages",
  "/my-offers",
  "/admin",
  "/value",
];

const isUnder = (path: string, prefix: string) =>
  prefix === "/"
    ? path === "/"
    : path === prefix || path.startsWith(`${prefix}/`);

/** Whether the page at this website path ("/news/12", without its query) shows the Share button. */
export function canSharePath(path: string | null | undefined): boolean {
  if (!path) return false;
  return SHARE_PAGE_PATHS.some((p) => isUnder(path, p));
}

/** Longest page title put in a shared message (characters). */
export const SHARE_TITLE_MAX = 120;

/**
 * The page's title for the shared message ("Opportunities - Contactfoot"): one line, without control or direction
 * characters, at most SHARE_TITLE_MAX characters ("…" when cut); "Contactfoot" when there is none.
 */
export function shareTitle(raw: unknown): string {
  const text =
    typeof raw === "string"
      ? Array.from(raw)
          .map((ch) => {
            const code = ch.codePointAt(0) ?? 0;
            const hidden =
              code < 0x20 ||
              (code >= 0x7f && code <= 0x9f) ||
              code === 0x200e ||
              code === 0x200f ||
              (code >= 0x202a && code <= 0x202e) ||
              (code >= 0x2066 && code <= 0x2069);
            return hidden ? " " : ch;
          })
          .join("")
          .replace(/\s+/g, " ")
          .trim()
      : "";
  if (!text) return "Contactfoot";
  const chars = Array.from(text);
  return chars.length > SHARE_TITLE_MAX
    ? `${chars
        .slice(0, SHARE_TITLE_MAX - 1)
        .join("")
        .trimEnd()}…`
    : text;
}

/** The text handed to the share sheet (WhatsApp, SMS…): the page's title, then its public address on a new line. */
export const shareMessage = (title: string, url: string): string =>
  `${shareTitle(title)}\n${url}`;

/**
 * Where a Contactfoot link opens in the app, as the app's own navigation: the Home tab for the website's Home, the
 * Opportunities tab, the My space or Network tab for the pages of their menu group (`groups`: the groups' page paths),
 * else above the tabs (Football, Data, Plans, sign-in, Settings, an address the app doesn't know).
 */
export type LinkPlace =
  | "home"
  | "opportunities"
  | "my_space"
  | "network"
  | "above";

export function linkPlace(
  path: string,
  groups: { my_space: readonly string[]; network: readonly string[] },
): LinkPlace {
  if (path === "/") return "home";
  if (isUnder(path, "/opportunities")) return "opportunities";
  if (groups.my_space.some((p) => p !== "/" && isUnder(path, p)))
    return "my_space";
  if (groups.network.some((p) => p !== "/" && isUnder(path, p)))
    return "network";
  return "above";
}

// ---- Phone app part 6 (decisions.md 2026-12-28): Home's newest offers and next trial days, small phones (320 dp),
// the new-version notice.

/** How many offers and trial days Home shows (the API's HomeController::LIST_SIZE). */
export const HOME_LIST_SIZE = 3;

/** An offer card on Home: codes (translated by the app), the club's name, the place, the deadline. */
export interface HomeOffer {
  id: number;
  role: string | null;
  position: string | null;
  type: string | null;
  level: string | null;
  club: string;
  city: string;
  country: string | null;
  countryName: string | null;
  ageMin: number | null;
  ageMax: number | null;
  deadline: string | null;
  womens: boolean;
}

/** A trial day card on Home. */
export interface HomeTrialDay {
  id: number;
  title: string;
  club: string;
  city: string;
  country: string | null;
  countryName: string | null;
  date: string;
  time: string | null;
  position: string | null;
  ageMin: number | null;
  ageMax: number | null;
  womens: boolean;
  spotsLeft: number;
}

/** The newest app version and where to download it (both null: no notice). */
export interface AppRelease {
  latestVersion: string | null;
  downloadUrl: string | null;
}

/** GET /api/v1/home, checked. `offers` / `trialDays` are null when not known (numbers saved by an older app). */
export interface HomeFeed {
  stats: HomeNumbers;
  offers: HomeOffer[] | null;
  trialDays: HomeTrialDay[] | null;
  app: AppRelease;
}

const NO_RELEASE: AppRelease = { latestVersion: null, downloadUrl: null };

const obj = (v: unknown): Record<string, unknown> | null =>
  v && typeof v === "object" && !Array.isArray(v)
    ? (v as Record<string, unknown>)
    : null;

/** A one-line text of at most `max` characters (control and direction characters out), else "". */
function line(v: unknown, max: number): string {
  if (typeof v !== "string") return "";
  const clean = v
    .replace(
      /[\u0000-\u001f\u007f-\u009f\u200e\u200f\u202a-\u202e\u2066-\u2069]/g,
      " ",
    )
    .replace(/\s+/g, " ")
    .trim();
  return Array.from(clean).slice(0, max).join("");
}

const code = (v: unknown): string | null =>
  typeof v === "string" && /^[a-z0-9_]{1,40}$/.test(v) ? v : null;
const country = (v: unknown): string | null =>
  typeof v === "string" && /^[A-Z]{2}$/.test(v) ? v : null;
const age = (v: unknown): number | null =>
  typeof v === "number" && Number.isInteger(v) && v >= 0 && v <= 99 ? v : null;
const day = (v: unknown): string | null =>
  typeof v === "string" &&
  /^\d{4}-\d{2}-\d{2}$/.test(v) &&
  !Number.isNaN(new Date(`${v}T00:00:00Z`).getTime())
    ? v
    : null;
const id = (v: unknown): number | null =>
  typeof v === "number" && Number.isSafeInteger(v) && v > 0 ? v : null;

function readOffer(raw: unknown): HomeOffer | null {
  const o = obj(raw);
  const offerId = o ? id(o.id) : null;
  if (!o || offerId === null) return null;
  return {
    id: offerId,
    role: code(o.role),
    position: code(o.position),
    type: code(o.type),
    level: code(o.level),
    club: line(o.club, 120),
    city: line(o.city, 80),
    country: country(o.country),
    countryName: line(o.country_name ?? o.countryName, 80) || null,
    ageMin: age(o.age_min ?? o.ageMin),
    ageMax: age(o.age_max ?? o.ageMax),
    deadline: day(o.deadline),
    womens: (o.is_womens ?? o.womens) === true,
  };
}

function readTrialDay(raw: unknown): HomeTrialDay | null {
  const o = obj(raw);
  const dayId = o ? id(o.id) : null;
  const date = o ? day(o.date) : null;
  if (!o || dayId === null || date === null) return null;
  const spots = o.spots_left ?? o.spotsLeft;
  return {
    id: dayId,
    title: line(o.title, 120),
    club: line(o.club, 120),
    city: line(o.city, 80),
    country: country(o.country),
    countryName: line(o.country_name ?? o.countryName, 80) || null,
    date,
    time:
      typeof o.time === "string" && /^([01]\d|2[0-3]):[0-5]\d$/.test(o.time)
        ? o.time
        : null,
    position: code(o.position),
    ageMin: age(o.age_min ?? o.ageMin),
    ageMax: age(o.age_max ?? o.ageMax),
    womens: (o.is_womens ?? o.womens) === true,
    spotsLeft:
      typeof spots === "number" && Number.isInteger(spots) && spots >= 0
        ? spots
        : 0,
  };
}

function readList<T>(raw: unknown, read: (v: unknown) => T | null): T[] | null {
  if (!Array.isArray(raw)) return null;
  const out: T[] = [];
  for (const item of raw) {
    const v = read(item);
    if (v) out.push(v);
    if (out.length === HOME_LIST_SIZE) break;
  }
  return out;
}

/** A version of 1 to 4 whole numbers ("1.2.0"), else null. */
export function parseVersion(v: unknown): number[] | null {
  if (typeof v !== "string") return null;
  const t = v.trim();
  if (!/^\d{1,5}(\.\d{1,5}){0,3}$/.test(t)) return null;
  return t.split(".").map(Number);
}

/** -1, 0 or 1 ("1.2" = "1.2.0" < "1.10"); null when one of them is not a version. */
export function compareVersions(a: unknown, b: unknown): -1 | 0 | 1 | null {
  const x = parseVersion(a);
  const y = parseVersion(b);
  if (!x || !y) return null;
  for (let i = 0; i < Math.max(x.length, y.length); i++) {
    const d = (x[i] ?? 0) - (y[i] ?? 0);
    if (d !== 0) return d < 0 ? -1 : 1;
  }
  return 0;
}

/** The address to download the app: http(s) only (never javascript:, intent:, file:), one piece, at most 500 characters. */
export function safeDownloadUrl(v: unknown): string | null {
  if (typeof v !== "string") return null;
  const t = v.trim();
  return t.length <= 500 && /^https?:\/\/[^\s/?#]+[^\s]*$/i.test(t) ? t : null;
}

function readRelease(raw: unknown): AppRelease {
  const o = obj(raw);
  if (!o) return NO_RELEASE;
  const version = o.latest_version ?? o.latestVersion;
  const url = safeDownloadUrl(o.download_url ?? o.downloadUrl);
  return parseVersion(version) && url
    ? { latestVersion: (version as string).trim(), downloadUrl: url }
    : NO_RELEASE;
}

/** The API's answer, checked: numbers (0 when missing), at most 3 valid cards per list, the release block. */
export function readHomeFeed(raw: unknown): HomeFeed {
  const o = obj(raw) ?? {};
  const s = obj(o.stats) ?? {};
  const n = (v: unknown) =>
    typeof v === "number" && Number.isFinite(v) && v >= 0 ? Math.floor(v) : 0;
  return {
    stats: {
      open_offers: n(s.open_offers),
      countries_covered: n(s.countries_covered),
      new_today: n(s.new_today),
    },
    offers: readList(o.offers, readOffer) ?? [],
    trialDays: readList(o.trial_days ?? o.trialDays, readTrialDay) ?? [],
    app: readRelease(o.app),
  };
}

/** The text saved on the phone for Home (numbers, cards, release, the language of the country names, the time). */
export function homeFeedToSave(
  feed: HomeFeed,
  locale: string,
  now: Date = new Date(),
): string {
  return JSON.stringify({
    stats: feed.stats,
    offers: feed.offers,
    trialDays: feed.trialDays,
    app: feed.app,
    locale,
    savedAt: now.toISOString(),
  });
}

/** What Home saved: the numbers' rules (readSavedHomeNumbers) plus the cards; an older save has numbers only (lists null). */
export interface SavedHomeFeed extends SavedHomeNumbers {
  feed: HomeFeed;
  locale: string | null;
}

export function readSavedHomeFeed(
  raw: string | null | undefined,
  now: Date = new Date(),
): SavedHomeFeed | null {
  const numbers = readSavedHomeNumbers(raw, now);
  if (!numbers || !raw) return null;
  const data = obj(JSON.parse(raw)) ?? {};
  return {
    ...numbers,
    feed: {
      stats: numbers.stats,
      offers: readList(data.offers, readOffer),
      trialDays: readList(data.trialDays, readTrialDay),
      app: readRelease(data.app),
    },
    locale: typeof data.locale === "string" ? data.locale : null,
  };
}

/**
 * The new-version notice: shown when the app's own version is lower than the newest one, there is a download address,
 * and the member has not hidden the notice for that version; else null (also when a version is not readable).
 */
export function updateNotice(
  ownVersion: unknown,
  release: AppRelease,
  dismissedVersion: string | null | undefined,
): { version: string; url: string } | null {
  const { latestVersion, downloadUrl } = release;
  if (!latestVersion || !downloadUrl || !safeDownloadUrl(downloadUrl))
    return null;
  if (compareVersions(ownVersion, latestVersion) !== -1) return null;
  if (
    dismissedVersion &&
    compareVersions(dismissedVersion, latestVersion) === 0
  )
    return null;
  return { version: latestVersion, url: downloadUrl };
}

/**
 * The header of the tabs (logo, then Share, bell and language). React Navigation keeps 16 dp around the title; Share
 * and the bell are 44 dp touch targets; the language button is 44 dp (or its label, at most 1.4× text size) plus its
 * margins. Below 340 dp the language button's margins shrink and the logo gets smaller (at most 120 dp), so the
 * header never overlaps on a 320 dp phone, even with the three buttons shown.
 */
export const HEADER = {
  logoWidth: 150,
  logoHeight: 27,
  narrowLogoWidth: 120,
  minLogoWidth: 88,
  narrowWidth: 340,
  titleMargin: 16,
  button: 44,
  languageMargin: 12,
  narrowLanguageMargin: 4,
  languagePadding: 10,
  languageFontSize: 14,
  maxFontScale: 1.4,
  gap: 6,
} as const;

/** Width (dp) of the language button's label box: 2 capital letters at the phone's text size plus padding. */
export function languageLabelWidth(fontScale = 1): number {
  const scale = Math.min(
    Math.max(Number.isFinite(fontScale) ? fontScale : 1, 1),
    HEADER.maxFontScale,
  );
  return Math.ceil(
    2 * HEADER.languagePadding + 2 * 0.72 * HEADER.languageFontSize * scale,
  );
}

export function headerLayout(
  screenWidth: number,
  fontScale = 1,
): {
  logoWidth: number;
  logoHeight: number;
  languageMargin: number;
  buttonsWidth: number;
} {
  const width =
    Number.isFinite(screenWidth) && screenWidth > 0 ? screenWidth : 360;
  const narrow = width < HEADER.narrowWidth;
  const languageMargin = narrow
    ? HEADER.narrowLanguageMargin
    : HEADER.languageMargin;
  const buttonsWidth =
    2 * HEADER.button +
    Math.max(HEADER.button, languageLabelWidth(fontScale)) +
    2 * languageMargin;
  const room = width - 2 * HEADER.titleMargin - buttonsWidth - HEADER.gap;
  const logoWidth = Math.max(
    HEADER.minLogoWidth,
    Math.floor(
      Math.min(narrow ? HEADER.narrowLogoWidth : HEADER.logoWidth, room),
    ),
  );
  return {
    logoWidth,
    logoHeight:
      Math.round(((logoWidth * HEADER.logoHeight) / HEADER.logoWidth) * 10) /
      10,
    languageMargin,
    buttonsWidth,
  };
}

/**
 * Home's cards (offers, trial days, services). The screen keeps 16 dp a side and a panel 18 dp inside; a trial day
 * card has a date box (52 dp, growing with the text size) next to its text. Below `minText` dp of text the date box
 * goes above the text instead. Service cards are 230 dp wide at least: one column below 2 × 230 + 10.
 */
export const HOME_CARD = {
  screenPadding: 16,
  panelPadding: 18,
  cardPadding: 12,
  dateBox: 52,
  gap: 10,
  minText: 150,
  serviceMinWidth: 230,
  maxContentWidth: 900,
  maxFontScale: 1.4,
} as const;

export function homeCardLayout(
  screenWidth: number,
  fontScale = 1,
): {
  contentWidth: number;
  dateBox: number;
  dateBeside: boolean;
  textWidth: number;
  serviceColumns: number;
} {
  const width =
    Number.isFinite(screenWidth) && screenWidth > 0 ? screenWidth : 360;
  const scale = Math.min(
    Math.max(Number.isFinite(fontScale) ? fontScale : 1, 1),
    HOME_CARD.maxFontScale,
  );
  const contentWidth =
    Math.min(width, HOME_CARD.maxContentWidth) - 2 * HOME_CARD.screenPadding;
  const inner =
    contentWidth - 2 * HOME_CARD.panelPadding - 2 * HOME_CARD.cardPadding;
  const dateBox = Math.ceil(HOME_CARD.dateBox * scale);
  const beside = inner - dateBox - HOME_CARD.gap;
  const dateBeside = beside >= HOME_CARD.minText;
  return {
    contentWidth,
    dateBox,
    dateBeside,
    textWidth: dateBeside ? beside : inner,
    serviceColumns:
      contentWidth >= 2 * HOME_CARD.serviceMinWidth + HOME_CARD.gap ? 2 : 1,
  };
}
