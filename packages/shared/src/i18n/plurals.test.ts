// Run: node --test packages/shared/src/i18n/plurals.test.ts   (Node 23.6+ runs TypeScript directly)
// Plural forms pass (B74 follow-up, decisions.md 2026-12-29 "Plural forms"): every text used with a numeric count
// has the plural forms each language needs (CLDR: ru one/few/many/other, ar zero/one/two/few/many/other, zh other,
// fr/es/pt/de/en one/other), the Arabic dual does not repeat the number ("مباراتان", not "2 مباراتان"), and no call
// site passes a formatted string as count (translate() then skips the plural forms: B267).
import assert from "node:assert/strict";
import { readdirSync, readFileSync, statSync } from "node:fs";
import { join } from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";

const LANGS = ["fr", "en", "es", "pt", "de", "ru", "zh", "ar"] as const;
const INTL: Record<string, string> = {
  fr: "fr-FR",
  en: "en-GB",
  es: "es-ES",
  pt: "pt-PT",
  de: "de-DE",
  ru: "ru-RU",
  zh: "zh-CN",
  ar: "ar",
};
const NEEDS: Record<string, string[]> = {
  ru: ["one", "few", "many", "other"],
  ar: ["zero", "one", "two", "few", "many", "other"],
  zh: ["other"],
};
const CATEGORIES = ["zero", "one", "two", "few", "many", "other"];
const root = fileURLToPath(new URL("../../../../", import.meta.url));
const load = (l: string): Record<string, string> =>
  JSON.parse(
    readFileSync(new URL(`./locales/${l}.json`, import.meta.url), "utf8"),
  );
const catalogs = Object.fromEntries(LANGS.map((l) => [l, load(l)]));

/** Plural keys: an English "<key>.one" with an "<key>.other" next to it. */
const pluralKeys = Object.keys(catalogs.en)
  .filter(
    (k) =>
      k.endsWith(".one") &&
      catalogs.en[k.replace(/\.one$/, ".other")] !== undefined,
  )
  .map((k) => k.slice(0, -4));

/**
 * Plain texts used with a count where the number is a value, not tied to a noun ("Accounts found: {count}",
 * "Applications ({count})", "{count} / {max}"): no plural form is needed in any language.
 */
const COUNT_AS_VALUE = new Set([
  "admin.accounts.found",
  "admin.accounts.suspended_only",
  "admin.career.requested_only",
  "admin.reason.count",
  "admin.reports.reports_count",
  "admin.verify.decided",
  "admin.verify.waiting",
  "club_offers.applicants.title",
  "talent.count.shortlist",
  "talent.notes.stars",
  "trial_days.edit.capacity_min",
  "trial_days.errors.capacity_below_registered",
  "video_studio.videos.count",
  "virtual_trials.club.submissions",
  "agents.edit.work_countries",
  // a fixed number of entries (10, CoachesController::MAX_CAREER_SHOWN): "10 записей", "10 محطات" are right
  "coaches.career.more",
]);

/**
 * Arabic "two" forms that keep the number: the count is part of "x of y" or "x/y", or a verb or an adjective
 * follows it, so there is no dual noun that would say "two" on its own.
 */
const AR_TWO_KEEPS_NUMBER = new Set([
  "trial_days.club.registered",
  "home.steps.training_count",
  "virtual_trials.drills_done_count",
  "virtual_trials.club.received",
  "virtual_trials.club.new_count",
  "club_offers.new_count",
  "notifications.unread",
]);

/**
 * Stream A's files, not changed in this pass (open point in the report): the "Women's football" counters (spec 59, the
 * Arabic dual still repeats the number) and Scholarships' "{count} days left" (pages/scholarships passes number(days)).
 */
const STREAM_A_PENDING = new Set([
  "womens.kpi.coaches",
  "womens.kpi.offers",
  "womens.kpi.players",
  "scholarships.days_left",
]);
const STREAM_A_FILES = ["pages/scholarships/index.tsx"];

/** Integers 0..1000 per plural category of a language. */
const spread = (l: string) => {
  const rules = new Intl.PluralRules(INTL[l]);
  const n: Record<string, number> = {};
  for (let i = 0; i <= 1000; i++)
    n[rules.select(i)] = (n[rules.select(i)] ?? 0) + 1;
  return n;
};

test("plural keys have the forms each language needs and no plain key that would win over them", () => {
  assert.ok(
    pluralKeys.length > 30,
    `only ${pluralKeys.length} plural keys found`,
  );
  for (const l of LANGS) {
    const m = catalogs[l];
    for (const key of pluralKeys) {
      assert.equal(
        m[key],
        undefined,
        `${l}: plain "${key}" hides its plural forms`,
      );
      for (const form of NEEDS[l] ?? ["one", "other"])
        assert.ok(m[`${key}.${form}`], `${l}: ${key}.${form} missing`);
    }
  }
});

test("forms that stand for several numbers show the number, and every form keeps the other placeholders", () => {
  for (const l of LANGS) {
    const m = catalogs[l];
    const counts = spread(l);
    for (const key of pluralKeys) {
      const other = m[`${key}.other`];
      const params = [...other.matchAll(/\{(\w+)\}/g)].map((x) => x[1]);
      for (const c of CATEGORIES) {
        const text = m[`${key}.${c}`];
        if (text === undefined) continue;
        for (const p of params.filter((p) => p !== "count"))
          assert.ok(text.includes(`{${p}}`), `${l}: ${key}.${c} lost {${p}}`);
        // "one" in Russian is 1, 21, 31…; in French 0 and 1: such a form can't say "the video" without the number.
        if (params.includes("count") && (counts[c] ?? 0) > 1)
          assert.ok(
            text.includes("{count}"),
            `${l}: ${key}.${c} stands for ${counts[c]} numbers but has no {count}: "${text}"`,
          );
      }
    }
  }
});

test("Arabic dual: the two form doesn't repeat the number, and labels next to a number use the plural word", () => {
  const ar = catalogs.ar;
  for (const key of pluralKeys) {
    if (STREAM_A_PENDING.has(key)) continue;
    const two = ar[`${key}.two`];
    if (ar[`${key}.other`].includes("{count}")) {
      if (!AR_TWO_KEEPS_NUMBER.has(key))
        assert.ok(
          !two.includes("{count}"),
          `ar: ${key}.two repeats the number: "${two}"`,
        );
    } else {
      // The page writes the number itself (a big counter with this label under it): "2" + "مباريات", not "2 مباراتان".
      assert.equal(
        two,
        ar[`${key}.few`],
        `ar: ${key}.two is a dual next to the number "2": "${two}"`,
      );
    }
  }
});

/** Every .ts / .tsx file under a folder (no node_modules). */
function files(dir: string, out: string[] = []): string[] {
  for (const name of readdirSync(dir)) {
    if (name === "node_modules" || name.startsWith(".")) continue;
    const p = join(dir, name);
    if (statSync(p).isDirectory()) files(p, out);
    else if (
      /\.(tsx?|php)$/.test(name) &&
      !/\.test\.ts$/.test(name) &&
      !/\.d\.ts$/.test(name)
    )
      out.push(p);
  }
  return out;
}
const code = [
  ...files(join(root, "backend/resources/js")),
  ...files(join(root, "mobile/src")),
  ...files(join(root, "backend/app")),
].map((p) => ({ p: p.slice(root.length), src: readFileSync(p, "utf8") }));

test("every text used with a count has plural forms, or shows the count as a value", () => {
  const used = new Map<string, string>();
  for (const { p, src } of code) {
    // t('key', { …count… }) in the pages and the app
    for (const m of src.matchAll(
      /\bt\(\s*(['"`])((?:(?!\1).)+)\1\s*,\s*\{([^{}]*)\}/g,
    ))
      if (/(^|[\s,{])count\s*[:,}]|(^|[\s,{])count\s*$/.test(m[3]))
        used.set(m[2], p);
    // ['key' => '…', 'params' => ['count' => …]] sent by the server (Home's next steps)
    for (const m of src.matchAll(
      /'key' => '([^']+)', 'params' => \[[^\]]*'count' =>/g,
    ))
      used.set(m[1], p);
  }
  assert.ok(used.size > 30, `only ${used.size} call sites found`);
  const problems: string[] = [];
  for (const [key, p] of used) {
    if (key.includes("${")) {
      const re = new RegExp(
        `^${key.replace(/[.*+?^()|[\]\\]/g, "\\$&").replace(/\$\{[^}]*\}/g, "[\\w.]+")}$`,
      );
      if (!pluralKeys.some((k) => re.test(k)))
        problems.push(`${key} (${p}): no plural key matches`);
    } else if (
      pluralKeys.includes(key) ||
      COUNT_AS_VALUE.has(key) ||
      STREAM_A_PENDING.has(key)
    )
      continue;
    // a text without {count} (the count is passed but not shown) needs no form
    else if (
      catalogs.en[key] !== undefined &&
      !catalogs.en[key].includes("{count}")
    )
      continue;
    else problems.push(`${key} (${p})`);
  }
  assert.deepEqual(problems, [], "counted texts without plural forms");
});

test("texts that show the count as a value keep it apart from any noun in every language", () => {
  for (const key of COUNT_AS_VALUE)
    for (const l of LANGS) {
      const text = catalogs[l][key];
      assert.ok(text, `${l}: ${key} missing`);
      assert.ok(text.includes("{count}"), `${l}: ${key} has no {count}`);
    }
});

test("no call site passes a formatted string as count (B267)", () => {
  const found: string[] = [];
  for (const { p, src } of code) {
    if (
      p.endsWith(".php") ||
      STREAM_A_FILES.some((f) => p.replace(/\\/g, "/").endsWith(f))
    )
      continue;
    for (const m of src.matchAll(
      /\bcount:\s*(?:(?:number|num|fmt|format\w*|String|f\.\w+)\(|`|[\w.]+\.toLocaleString\(|[\w.]+\.toString\()/g,
    ))
      found.push(`${p}: ${src.slice(m.index, m.index + 40)}`);
  }
  assert.deepEqual(found, []);
});
