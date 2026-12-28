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
