// Run: node --test packages/shared/src/i18n/catalog.test.ts   (Node 23.6+ runs TypeScript directly)
// The website's one-chunk-per-language catalogs (decisions.md 2026-12-30 "Offers board under 3 s on 3G"): the tables
// built by catalogTables() must give exactly the texts the full files give (the language, then English, then French),
// for every key and every plural form, so loading one file instead of two or three changes nothing on screen.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { catalogTables, fallbackChain } from "./catalog.ts";

const LANGS = ["fr", "en", "es", "pt", "de", "ru", "zh", "ar"] as const;
const INTL: Record<string, string> = { fr: "fr-FR", en: "en-GB", es: "es-ES", pt: "pt-PT", de: "de-DE", ru: "ru-RU", zh: "zh-CN", ar: "ar-u-nu-latn" };
const files: Record<string, Record<string, string>> = Object.fromEntries(
  LANGS.map((l) => [l, JSON.parse(readFileSync(new URL(`./locales/${l}.json`, import.meta.url), "utf8"))]),
);

// The lookup order of translate() in ./index.ts (index.ts can't be loaded by node: extensionless imports and JSON
// imports): the key in each table, then for a numeric count <key>.<category> and <key>.other, table by table.
function lookup(catalog: readonly Record<string, string>[], key: string, locale: string, count?: number): string {
  for (const t of catalog) if (t[key] !== undefined && t[key] !== "") return t[key];
  if (count !== undefined) {
    const forms = [`${key}.${new Intl.PluralRules(INTL[locale]).select(count)}`, `${key}.other`];
    for (const t of catalog) for (const f of forms) if (t[f] !== undefined && t[f] !== "") return t[f];
  }
  return key;
}

const allKeys = [...new Set(LANGS.flatMap((l) => Object.keys(files[l])))];
const bases = [...new Set(allKeys.map((k) => k.replace(/\.(zero|one|two|few|many|other)$/, "")))];

for (const locale of LANGS) {
  test(`${locale}: one catalog gives the same texts as the full fallback files`, () => {
    const full = fallbackChain(locale).map((l) => files[l]);
    const tables = catalogTables(full);
    assert.equal(tables.length, full.length);
    assert.deepEqual(tables[0], files[locale], "the language's own table is kept whole");
    for (const key of allKeys) assert.equal(lookup(tables, key, locale), lookup(full, key, locale), key);
    for (const base of bases)
      for (const count of [0, 1, 2, 3, 5, 11, 21, 22, 100, 101, 1.5])
        assert.equal(lookup(tables, base, locale, count), lookup(full, base, locale, count), `${base} (${count})`);
    // Smaller than the files it replaces: only the fallback texts the language lacks are added.
    assert.ok(JSON.stringify(tables).length < JSON.stringify(full).length);
  });
}

test("a fallback text is kept only for keys no earlier table has a text for (empty texts count as missing)", () => {
  const tables = catalogTables([
    { a: "A", b: "", "n.other": "N" },
    { a: "a-en", b: "b-en", c: "c-en", "n.one": "n-en", d: "" },
    { a: "a-fr", c: "c-fr", e: "e-fr" },
  ]);
  assert.deepEqual(tables, [{ a: "A", b: "", "n.other": "N" }, { b: "b-en", c: "c-en", "n.one": "n-en" }, { e: "e-fr" }]);
  assert.deepEqual(fallbackChain("en"), ["en", "fr"]);
  assert.deepEqual(fallbackChain("ar"), ["ar", "en", "fr"]);
});
