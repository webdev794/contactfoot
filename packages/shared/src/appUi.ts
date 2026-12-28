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
