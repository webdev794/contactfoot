// Fallback order of the translations and the website's one-file-per-language catalogs (decisions.md 2026-12-30
// "Offers board under 3 s on 3G"). No imports: used by backend/vite.config.js at build time and by node tests.

/** Fallback order for a missing key: the locale itself, then English, then French. */
export const fallbackChain = <L extends string>(
  locale: L,
): (L | "en" | "fr")[] => [...new Set<L | "en" | "fr">([locale, "en", "fr"])];

/**
 * The tables translate() needs for one language, built from its fallback chain's full files: the language's own
 * table, then from each fallback only the keys no earlier table has a text for. translate() looks a key (and each
 * plural form) up table by table and returns the first non-empty text, so an entry left out here was never
 * reachable: the result is the same for every key and count, but the website sends one small file per language
 * instead of the language + English + French in full (only fr+en today: ar was 3 files, about 900 KB unpacked).
 */
export function catalogTables(
  chain: readonly Record<string, string>[],
): Record<string, string>[] {
  const seen = new Set<string>();
  return chain.map((table, i) => {
    const kept: Record<string, string> = {};
    for (const [key, text] of Object.entries(table)) {
      if (i === 0) kept[key] = text;
      else if (text !== "" && !seen.has(key)) kept[key] = text;
    }
    for (const [key, text] of Object.entries(kept))
      if (text !== "") seen.add(key);
    return kept;
  });
}
