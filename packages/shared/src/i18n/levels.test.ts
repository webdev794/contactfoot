// Run: node --test packages/shared/src/i18n/levels.test.ts   (Node 23.6+ runs TypeScript directly)
// B265: the player card's note quotes the career level tags with exactly the tag texts, and the tags are
// singular (one entry each); the other texts that quote the "declared" tag use the same words.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";

const LANGS = ["fr", "en", "es", "pt", "de", "ru", "zh", "ar"] as const;
const LEVELS = ["declared", "trial_day", "club_confirmed"] as const;
const load = (l: string): Record<string, string> =>
  JSON.parse(
    readFileSync(new URL(`./locales/${l}.json`, import.meta.url), "utf8"),
  );
const fill = (text: string, params: Record<string, string>) =>
  text.replace(/\{(\w+)\}/g, (m, k: string) => params[k] ?? m);

for (const l of LANGS) {
  const m = load(l);

  test(`B265 ${l}: the card note quotes the three tag texts exactly`, () => {
    const tags = Object.fromEntries(
      LEVELS.map((k) => [k, m[`verification_levels.${k}`]]),
    );
    for (const k of LEVELS)
      assert.ok(tags[k], `${l}: verification_levels.${k} missing`);
    const raw = m["player_card.levels_note"];
    for (const k of LEVELS)
      assert.ok(raw.includes(`{${k}}`), `${l}: note has no {${k}}`);
    const note = fill(raw, tags);
    assert.ok(!/\{\w+\}/.test(note), `${l}: placeholder left in "${note}"`);
    for (const k of LEVELS)
      assert.ok(
        note.includes(tags[k]),
        `${l}: note does not quote "${tags[k]}"`,
      );
  });

  test(`B265 ${l}: the "declared" tag is the singular form (as on coaches' My career)`, () => {
    assert.equal(m["verification_levels.declared"], m["coach_career.declared"]);
  });

  test(`B265 ${l}: texts quoting the "declared" tag use its exact words`, () => {
    const tag = m["verification_levels.declared"];
    for (const key of [
      "career.edit_resets",
      "career.club.intro",
      "compare.notes.real_data",
      "admin.career.unmark",
      "admin.career.unmark_title",
      "admin.career.last.declared",
      "notifications.admin_career_declared",
    ]) {
      assert.ok(m[key]?.includes(tag), `${l}: ${key} does not quote "${tag}"`);
    }
  });
}
