// Run: node --test packages/shared/src/i18n/ages.test.ts   (Node 23.6+ runs TypeScript directly)
// B275: in Russian the word after a number agrees with it (21 год / года, 23 года, 25 лет), so an age text with a
// placeholder never puts a fixed "лет" / "года" / "год" after it: the texts say "Возраст 18–23", "Возраст до 21".
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";

const ru: Record<string, string> = JSON.parse(
  readFileSync(new URL("./locales/ru.json", import.meta.url), "utf8"),
);

/** Stream A's texts, left to stream A (open point): Scholarships (spec 45) and the player card (spec 69d). */
const STREAM_A = /^(scholarships\.|player_card\.)/;

/** Plural keys carry their own forms (key.one / .few / .many). */
const PLURAL = /\.(zero|one|two|few|many|other)$/;

const fill = (text: string, params: Record<string, number>) =>
  text.replace(/\{(\w+)\}/g, (m, k: string) => String(params[k] ?? m));

test("B275 ru: no age range or limit puts a fixed year word after its number", () => {
  const bad = Object.entries(ru).filter(
    ([key, text]) =>
      !STREAM_A.test(key) &&
      !PLURAL.test(key) &&
      /\{(min|max|from|to)\}\s*(лет|года|год)(?!\p{L})/u.test(text),
  );
  assert.deepEqual(bad, []);
});

test("B275 ru: the age labels of the cards read well for any age", () => {
  for (const [key, params, expected] of [
    ["opportunities.ages", { min: 18, max: 23 }, "Возраст 18–23"],
    ["virtual_trials.ages", { min: 16, max: 21 }, "Возраст 16–21"],
    ["opportunities.ages_from", { min: 21 }, "Возраст от 21"],
    ["opportunities.ages_to", { max: 21 }, "Возраст до 21"],
    [
      "opportunities.block.age_players_to",
      { max: 21 },
      "Возраст игроков для этого предложения: до 21.",
    ],
    [
      "trial_days.errors.age_between",
      { min: 18, max: 23 },
      "Возраст игроков для этого дня просмотров: от 18 до 23.",
    ],
  ] as const)
    assert.equal(fill(ru[key], params), expected, key);
});
