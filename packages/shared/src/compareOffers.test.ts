// Run: node --test packages/shared/src/compareOffers.test.ts   (Node 23.6+ runs TypeScript directly)
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import {
  compareOffers,
  EXAMPLE_OFFERS,
  eurToXof,
  isAbroad,
  isFilled,
  LEAGUE_LEVEL_POINTS,
  MAX_MONTHS,
  MAX_OFFERS,
  MAX_SALARY_EUR,
  newOffer,
  parseWholeNumber,
  scoreOffer,
} from "./compareOffers.ts";
import type { ComparedOffer, OfferWarning } from "./compareOffers.ts";

const adult = { minor: false };
const minor = { minor: true };

/** A complete, clean offer to change one thing at a time. */
const offer = (over: Partial<ComparedOffer> = {}): ComparedOffer => ({
  club: "FC Test",
  country: "FR",
  salary: 2000,
  months: 24,
  level: "african_top_flight",
  housing: true,
  flights: true,
  writtenContract: true,
  askedForMoney: false,
  ...over,
});

const codes = (warnings: OfferWarning[]) =>
  warnings.map((w) => `${w.level}:${w.code}`);

test("the design's examples: SK Nordvik 62/100 without warnings, FC Atlantique 0/100 with two red and two amber warnings", () => {
  const [a, b] = EXAMPLE_OFFERS;
  const ra = scoreOffer(a, adult);
  assert.equal(ra.score, 62);
  assert.deepEqual(ra.warnings, []);
  assert.equal(ra.red, false);

  const rb = scoreOffer(b, adult);
  assert.equal(rb.score, 0);
  assert.equal(rb.red, true);
  assert.deepEqual(codes(rb.warnings), [
    "red:asked_for_money",
    "red:no_written_contract",
    "amber:no_housing",
    "amber:very_long_contract",
  ]);

  const { strongest } = compareOffers(EXAMPLE_OFFERS, adult);
  assert.deepEqual(strongest, { kind: "offer", index: 0, score: 62 });
});

test("prototype weights: salary up to 40 (capped at €5,000), league 6 a step, housing 8, flights 5, contract 10, length up to 10 (capped at 36 months)", () => {
  const top = offer({
    salary: 5000,
    months: 36,
    level: "europe_top_flight",
  });
  assert.equal(scoreOffer(top, adult).score, 97);
  assert.equal(
    scoreOffer({ ...top, salary: 50000, months: 48 }, adult).score,
    97,
  );
  // 2,500 € → 20 points; 18 months → 5 points.
  const base = {
    ...newOffer(),
    club: "X",
    level: "local_amateur",
    writtenContract: false,
  };
  assert.equal(
    scoreOffer({ ...base, salary: 2500, months: 18 }, adult).score,
    25,
  );
  assert.equal(
    scoreOffer({ ...base, salary: 0, months: 0, housing: true }, adult).score,
    8,
  );
  assert.equal(
    scoreOffer({ ...base, salary: 0, months: 0, flights: true }, adult).score,
    5,
  );
  assert.equal(
    scoreOffer({ ...base, salary: 0, months: 0, writtenContract: true }, adult)
      .score,
    10,
  );
  assert.deepEqual(
    Object.entries(LEAGUE_LEVEL_POINTS).map(
      ([level]) =>
        scoreOffer({ ...base, salary: 0, months: 0, level }, adult).score,
    ),
    [0, 6, 12, 18, 24],
  );
  // An unknown level counts nothing (never a crash).
  assert.equal(
    scoreOffer({ ...base, salary: 0, months: 0, level: "nope" }, adult).score,
    0,
  );
});

test("asked to pay always wins: score 0 and a red warning, whatever the rest", () => {
  const best = offer({
    salary: 5000,
    months: 36,
    level: "europe_top_flight",
    askedForMoney: true,
  });
  const r = scoreOffer(best, adult);
  assert.equal(r.score, 0);
  assert.equal(r.red, true);
  assert.deepEqual(codes(r.warnings), ["red:asked_for_money"]);
  assert.deepEqual(
    compareOffers([best, offer({ salary: 600 })], adult).strongest,
    {
      kind: "offer",
      index: 1,
      score: scoreOffer(offer({ salary: 600 }), adult).score,
    },
  );
});

test("no written contract is red; housing not covered is amber", () => {
  assert.deepEqual(
    codes(scoreOffer(offer({ writtenContract: false }), adult).warnings),
    ["red:no_written_contract"],
  );
  const noHousing = scoreOffer(offer({ housing: false }), adult);
  assert.deepEqual(codes(noHousing.warnings), ["amber:no_housing"]);
  assert.equal(noHousing.red, false);
});

test("low salary: under €500 a month is amber, 500 is not, an empty salary is not", () => {
  assert.deepEqual(codes(scoreOffer(offer({ salary: 499 }), adult).warnings), [
    "amber:low_salary",
  ]);
  assert.deepEqual(
    codes(scoreOffer(offer({ salary: 500 }), adult).warnings),
    [],
  );
  assert.deepEqual(codes(scoreOffer(offer({ salary: 0 }), adult).warnings), []);
});

test("very long contract (over 48 months) is amber for adults", () => {
  assert.deepEqual(
    codes(scoreOffer(offer({ months: 48 }), adult).warnings),
    [],
  );
  assert.deepEqual(codes(scoreOffer(offer({ months: 49 }), adult).warnings), [
    "amber:very_long_contract",
  ]);
});

test("under 18: more than 36 months is red (FIFA art. 18.2), and replaces the amber 'very long' warning", () => {
  assert.deepEqual(
    codes(scoreOffer(offer({ months: 36 }), minor).warnings),
    [],
  );
  assert.deepEqual(codes(scoreOffer(offer({ months: 37 }), minor).warnings), [
    "red:minor_long_contract",
  ]);
  assert.deepEqual(codes(scoreOffer(offer({ months: 60 }), minor).warnings), [
    "red:minor_long_contract",
  ]);
  // Adults never get the minors' warning.
  assert.deepEqual(
    codes(scoreOffer(offer({ months: 37 }), adult).warnings),
    [],
  );
});

test("under 18: a club in another country than the player's own is red (FIFA art. 19), only when both countries are known", () => {
  const home = { minor: true, homeCountry: "SN" };
  assert.deepEqual(codes(scoreOffer(offer({ country: "FR" }), home).warnings), [
    "red:minor_abroad",
  ]);
  assert.deepEqual(
    codes(scoreOffer(offer({ country: "SN" }), home).warnings),
    [],
  );
  assert.deepEqual(
    codes(scoreOffer(offer({ country: "" }), home).warnings),
    [],
  );
  assert.deepEqual(
    codes(scoreOffer(offer({ country: "FR" }), { minor: true }).warnings),
    [],
  );
  assert.deepEqual(
    codes(
      scoreOffer(offer({ country: "FR" }), { minor: false, homeCountry: "SN" })
        .warnings,
    ),
    [],
  );
  assert.equal(isAbroad("FR", "SN"), true);
  assert.equal(isAbroad("SN", "SN"), false);
  assert.equal(isAbroad("FR", null), false);
});

test("warnings come in rule order, red first", () => {
  const r = scoreOffer(
    offer({
      askedForMoney: true,
      writtenContract: false,
      months: 40,
      country: "FR",
      salary: 300,
      housing: false,
    }),
    { minor: true, homeCountry: "CI" },
  );
  assert.deepEqual(codes(r.warnings), [
    "red:asked_for_money",
    "red:no_written_contract",
    "red:minor_long_contract",
    "red:minor_abroad",
    "amber:low_salary",
    "amber:no_housing",
  ]);
});

test("strongest offer: best score without a red warning, the first one on a tie", () => {
  const a = offer({ club: "A", salary: 1000 });
  const b = offer({ club: "B", salary: 3000 });
  const c = offer({ club: "C", salary: 3000 });
  assert.equal(compareOffers([a, b, c], adult).strongest.kind, "offer");
  assert.deepEqual(compareOffers([a, b, c], adult).strongest, {
    kind: "offer",
    index: 1,
    score: scoreOffer(b, adult).score,
  });
  // A red warning never wins, even with a higher score.
  const redB = { ...b, writtenContract: false, salary: 5000 };
  assert.equal(
    (
      compareOffers([a, redB], adult).strongest as {
        kind: "offer";
        index: number;
      }
    ).index,
    0,
  );
  // Under 18 the FIFA warnings count too.
  const long = offer({ club: "L", salary: 4000, months: 48 });
  assert.deepEqual(compareOffers([a, long], adult).strongest, {
    kind: "offer",
    index: 1,
    score: scoreOffer(long, adult).score,
  });
  assert.deepEqual(compareOffers([a, long], minor).strongest, {
    kind: "offer",
    index: 0,
    score: scoreOffer(a, minor).score,
  });
});

test("no strongest offer when every filled-in offer has a red warning, or nothing is filled in", () => {
  assert.deepEqual(
    compareOffers(
      [offer({ askedForMoney: true }), offer({ writtenContract: false })],
      adult,
    ).strongest,
    { kind: "all_red" },
  );
  assert.deepEqual(compareOffers([newOffer(), newOffer()], adult).strongest, {
    kind: "none_filled",
  });
  assert.deepEqual(compareOffers([], adult).strongest, { kind: "none_filled" });
  // An empty column is never the strongest, even next to red offers.
  assert.deepEqual(
    compareOffers([offer({ askedForMoney: true }), newOffer()], adult)
      .strongest,
    { kind: "all_red" },
  );
});

test("an offer counts once it has a club name or a salary", () => {
  assert.equal(isFilled(newOffer()), false);
  assert.equal(isFilled({ ...newOffer(), club: "   " }), false);
  assert.equal(isFilled({ ...newOffer(), club: "FC X" }), true);
  assert.equal(isFilled({ ...newOffer(), salary: 900 }), true);
});

test("a new offer has the prototype defaults; three offers at most, 72 months at most", () => {
  assert.deepEqual(newOffer(), {
    club: "",
    country: "",
    salary: 0,
    months: 12,
    level: "african_top_flight",
    housing: false,
    flights: false,
    writtenContract: true,
    askedForMoney: false,
  });
  assert.equal(MAX_OFFERS, 3);
  assert.equal(MAX_MONTHS, 72);
  // Out-of-range numbers are read within the limits (never NaN or a negative score).
  const r = scoreOffer(
    offer({ salary: -50, months: Number.NaN, housing: false }),
    adult,
  );
  assert.ok(Number.isInteger(r.score) && r.score >= 0 && r.score <= 100);
  assert.deepEqual(codes(scoreOffer(offer({ months: 999 }), adult).warnings), [
    "amber:very_long_contract",
  ]);
});

test("typed numbers: separators, currency, other digits, cents and limits", () => {
  assert.equal(parseWholeNumber("1800", MAX_SALARY_EUR), 1800);
  assert.equal(parseWholeNumber(" 1 800 € ", MAX_SALARY_EUR), 1800);
  assert.equal(parseWholeNumber("1.800", MAX_SALARY_EUR), 1800);
  assert.equal(parseWholeNumber("1,800", MAX_SALARY_EUR), 1800);
  assert.equal(parseWholeNumber("1\u202f800", MAX_SALARY_EUR), 1800);
  assert.equal(parseWholeNumber("1,800.50", MAX_SALARY_EUR), 1800);
  assert.equal(parseWholeNumber("1.800,5", MAX_SALARY_EUR), 1800);
  assert.equal(parseWholeNumber("١٨٠٠", MAX_SALARY_EUR), 1800);
  assert.equal(parseWholeNumber("١٬٨٠٠٫٥٠", MAX_SALARY_EUR), 1800);
  assert.equal(parseWholeNumber("１８００", MAX_SALARY_EUR), 1800);
  assert.equal(parseWholeNumber("24 mois", MAX_MONTHS), 24);
  assert.equal(parseWholeNumber("", MAX_SALARY_EUR), 0);
  assert.equal(parseWholeNumber("abc", MAX_SALARY_EUR), 0);
  assert.equal(parseWholeNumber("120", MAX_MONTHS), MAX_MONTHS);
  assert.equal(
    parseWholeNumber("9".repeat(400), MAX_SALARY_EUR),
    MAX_SALARY_EUR,
  );
});

test("CFA francs at the fixed parity, rounded to 1,000 F", () => {
  assert.equal(eurToXof(1800), 1181000);
  assert.equal(eurToXof(0), 0);
  assert.equal(eurToXof(1), 1000);
});

test("league levels are the code list of 'My estimated value', in its order", () => {
  const levels = JSON.parse(
    readFileSync(
      new URL("./codes/value_league_levels.json", import.meta.url),
      "utf8",
    ),
  );
  assert.deepEqual(Object.keys(LEAGUE_LEVEL_POINTS), levels);
  assert.ok(
    EXAMPLE_OFFERS.every((o) => levels.includes(o.level)) &&
      levels.includes(newOffer().level),
  );
});
