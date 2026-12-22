// Run: node --test packages/shared/src/compareOffers.test.ts   (Node 23.6+ runs TypeScript directly)
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import {
  cleanClubName,
  compareOffers,
  EUR_TO_XOF,
  EXAMPLE_OFFERS,
  eurToXof,
  isAbroad,
  isFilled,
  LEAGUE_LEVEL_POINTS,
  MAX_MONTHS,
  MAX_OFFERS,
  MAX_SALARY_EUR,
  MAX_SALARY_XOF,
  newOffer,
  parseAmount,
  parseMonths,
  scoreOffer,
  SCORE_RULES,
  xofToEur,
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
  assert.equal(ra.counted, true);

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

test("the design's examples for an under-18: Norway is abroad, FC Atlantique has no country", () => {
  const [a, b] = EXAMPLE_OFFERS;
  const home = { minor: true, homeCountry: "SN" };
  assert.deepEqual(codes(scoreOffer(a, home).warnings), ["red:minor_abroad"]);
  assert.deepEqual(codes(scoreOffer(b, home).warnings), [
    "red:asked_for_money",
    "red:no_written_contract",
    "red:minor_long_contract",
    "amber:no_housing",
    "amber:minor_no_country",
  ]);
  assert.deepEqual(compareOffers(EXAMPLE_OFFERS, home).strongest, {
    kind: "all_red",
  });
  // Own country not known yet (guest, parent, no country in the passport): Norway may be abroad (B201).
  assert.deepEqual(codes(scoreOffer(a, minor).warnings), [
    "red:minor_home_unknown",
  ]);
  assert.deepEqual(compareOffers(EXAMPLE_OFFERS, minor).strongest, {
    kind: "all_red",
  });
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

test("B211: a level named like an object property counts nothing (never NaN)", () => {
  for (const level of [
    "constructor",
    "toString",
    "__proto__",
    "hasOwnProperty",
    "valueOf",
  ]) {
    const r = scoreOffer({ ...newOffer(), club: "X", level }, adult);
    assert.equal(r.score, 13, level);
  }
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

test("B200: a red warning shows on an offer without a club or a salary, and the offer counts", () => {
  // A typical scam: an "agent" asks for a fee, names no club and no salary.
  const scam = {
    ...newOffer(),
    askedForMoney: true,
    writtenContract: false,
    months: 60,
  };
  assert.equal(isFilled(scam), false);
  const r = scoreOffer(scam, minor);
  assert.equal(r.counted, true);
  assert.equal(r.score, 0);
  assert.deepEqual(codes(r.warnings), [
    "red:asked_for_money",
    "red:no_written_contract",
    "red:minor_long_contract",
    "amber:no_housing",
    "amber:minor_no_country",
  ]);
  // Alone, it is not "nothing filled in": no offer is free of serious warnings.
  assert.deepEqual(compareOffers([scam], minor).strongest, {
    kind: "all_red",
  });
  // Next to a clean offer, the clean one is the strongest.
  assert.deepEqual(compareOffers([scam, offer()], adult).strongest, {
    kind: "offer",
    index: 1,
    score: scoreOffer(offer(), adult).score,
  });
  // Each red rule alone counts too: no written contract, a club abroad for an under-18.
  assert.equal(
    scoreOffer({ ...newOffer(), writtenContract: false }, adult).counted,
    true,
  );
  assert.deepEqual(
    codes(
      scoreOffer(
        { ...newOffer(), country: "FR" },
        { minor: true, homeCountry: "GH" },
      ).warnings,
    ),
    ["red:minor_abroad", "amber:no_housing"],
  );
  // A new, untouched column still doesn't count (no score, no warning shown).
  assert.equal(scoreOffer(newOffer(), adult).counted, false);
  assert.equal(scoreOffer(newOffer(), minor).counted, false);
  assert.equal(
    scoreOffer({ ...newOffer(), housing: true }, adult).counted,
    false,
  );
  assert.deepEqual(compareOffers([newOffer()], minor).strongest, {
    kind: "none_filled",
  });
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

test("B203: over €20,000 a month asks to check the currency (amber, the score is unchanged)", () => {
  assert.equal(SCORE_RULES.veryHighSalary, 20_000);
  assert.deepEqual(
    codes(scoreOffer(offer({ salary: 20_000 }), adult).warnings),
    [],
  );
  const cfaAsEuros = scoreOffer(
    offer({ salary: 300_000, level: "african_top_flight" }),
    adult,
  );
  assert.deepEqual(codes(cfaAsEuros.warnings), ["amber:very_high_salary"]);
  assert.equal(cfaAsEuros.red, false);
  assert.equal(
    cfaAsEuros.score,
    scoreOffer(offer({ salary: 5000 }), adult).score,
  );
  // The same amount typed in CFA francs is about €457: a low salary.
  assert.equal(xofToEur(300_000), 457);
  assert.deepEqual(
    codes(scoreOffer(offer({ salary: xofToEur(300_000) }), adult).warnings),
    ["amber:low_salary"],
  );
  assert.equal(xofToEur(eurToXof(1800)), 1800);
  assert.equal(xofToEur(0), 0);
  assert.equal(MAX_SALARY_XOF, Math.round(MAX_SALARY_EUR * EUR_TO_XOF));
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
  const home = { minor: true, homeCountry: "FR" };
  assert.deepEqual(codes(scoreOffer(offer({ months: 36 }), home).warnings), []);
  assert.deepEqual(codes(scoreOffer(offer({ months: 37 }), home).warnings), [
    "red:minor_long_contract",
  ]);
  assert.deepEqual(codes(scoreOffer(offer({ months: 60 }), home).warnings), [
    "red:minor_long_contract",
  ]);
  // Adults never get the minors' warning.
  assert.deepEqual(
    codes(scoreOffer(offer({ months: 37 }), adult).warnings),
    [],
  );
});

test("under 18: a club in another country than the player's own is red (FIFA art. 19)", () => {
  const home = { minor: true, homeCountry: "SN" };
  assert.deepEqual(codes(scoreOffer(offer({ country: "FR" }), home).warnings), [
    "red:minor_abroad",
  ]);
  assert.deepEqual(
    codes(scoreOffer(offer({ country: "SN" }), home).warnings),
    [],
  );
  // Adults never get the minors' warnings.
  assert.deepEqual(
    codes(
      scoreOffer(offer({ country: "FR" }), { minor: false, homeCountry: "SN" })
        .warnings,
    ),
    [],
  );
  assert.deepEqual(
    codes(scoreOffer(offer({ country: "FR" }), adult).warnings),
    [],
  );
  assert.deepEqual(
    codes(scoreOffer(offer({ country: "" }), adult).warnings),
    [],
  );
  assert.equal(isAbroad("FR", "SN"), true);
  assert.equal(isAbroad("SN", "SN"), false);
  assert.equal(isAbroad("FR", null), false);
});

test("B201: under 18 with the own country unknown, an offer with a country is red until the country is chosen", () => {
  for (const unknown of [
    { minor: true },
    { minor: true, homeCountry: null },
    { minor: true, homeCountry: "" },
  ]) {
    const r = scoreOffer(offer({ country: "NO" }), unknown);
    assert.deepEqual(codes(r.warnings), ["red:minor_home_unknown"]);
    assert.equal(r.red, true);
  }
  // Never named the strongest offer while the country is not chosen…
  assert.deepEqual(
    compareOffers([offer({ country: "NO" }), offer({ country: "SN" })], minor)
      .strongest,
    { kind: "all_red" },
  );
  // …and once it is: the club at home is fine, the one abroad is red.
  assert.deepEqual(
    compareOffers([offer({ country: "NO" }), offer({ country: "SN" })], {
      minor: true,
      homeCountry: "SN",
    }).strongest,
    { kind: "offer", index: 1, score: scoreOffer(offer(), adult).score },
  );
  // No country given for the club: amber "choose this club's country" (it may be abroad), whatever the own country.
  for (const context of [minor, { minor: true, homeCountry: "SN" }]) {
    const r = scoreOffer(offer({ country: "" }), context);
    assert.deepEqual(codes(r.warnings), ["amber:minor_no_country"]);
    assert.equal(r.red, false);
  }
});

test("B202: signs of a scam in the club's name: money or a 'guaranteed' visa or contract are red, other signs amber", () => {
  const signs = (flags: string[], outsideContact = false) =>
    offer({ clubSigns: { flags, outsideContact } });
  for (const flag of [
    "asks_for_money",
    "guaranteed_visa",
    "guaranteed_contract",
  ]) {
    const r = scoreOffer(signs([flag, "private_contact"]), adult);
    assert.deepEqual(codes(r.warnings), ["red:club_signs"], flag);
    // The score is unchanged (only "I am asked for money" makes it 0).
    assert.equal(r.score, scoreOffer(offer(), adult).score);
  }
  for (const flag of ["private_contact", "urgency", "identity_documents"])
    assert.deepEqual(
      codes(scoreOffer(signs([flag]), adult).warnings),
      ["amber:club_signs"],
      flag,
    );
  assert.deepEqual(codes(scoreOffer(signs([], true), adult).warnings), [
    "amber:club_signs",
  ]);
  assert.deepEqual(codes(scoreOffer(signs([]), adult).warnings), []);
  assert.deepEqual(
    codes(scoreOffer(offer({ clubSigns: null }), adult).warnings),
    [],
  );
  // A red club name is never the strongest offer.
  assert.deepEqual(
    compareOffers([signs(["asks_for_money"]), offer({ salary: 600 })], adult)
      .strongest,
    {
      kind: "offer",
      index: 1,
      score: scoreOffer(offer({ salary: 600 }), adult).score,
    },
  );
  assert.deepEqual(
    compareOffers([signs(["guaranteed_visa"])], adult).strongest,
    {
      kind: "all_red",
    },
  );
  // An amber club name can still be the strongest.
  assert.equal(
    compareOffers([signs(["urgency"])], adult).strongest.kind,
    "offer",
  );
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
      clubSigns: { flags: ["asks_for_money"], outsideContact: true },
    }),
    { minor: true, homeCountry: "CI" },
  );
  assert.deepEqual(codes(r.warnings), [
    "red:asked_for_money",
    "red:no_written_contract",
    "red:minor_long_contract",
    "red:minor_abroad",
    "red:club_signs",
    "amber:low_salary",
    "amber:no_housing",
  ]);
  const amberOnly = scoreOffer(
    offer({
      salary: 25_000,
      months: 60,
      country: "",
      housing: false,
      clubSigns: { flags: ["urgency"], outsideContact: false },
    }),
    adult,
  );
  assert.deepEqual(codes(amberOnly.warnings), [
    "amber:very_high_salary",
    "amber:no_housing",
    "amber:very_long_contract",
    "amber:club_signs",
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
  const home = { minor: true, homeCountry: "FR" };
  assert.deepEqual(compareOffers([a, long], adult).strongest, {
    kind: "offer",
    index: 1,
    score: scoreOffer(long, adult).score,
  });
  assert.deepEqual(compareOffers([a, long], home).strongest, {
    kind: "offer",
    index: 0,
    score: scoreOffer(a, home).score,
  });
});

test("no strongest offer when every offer that counts has a red warning, or nothing is filled in", () => {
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

test("an offer is filled in once it has a club name or a salary", () => {
  assert.equal(isFilled(newOffer()), false);
  assert.equal(isFilled({ ...newOffer(), club: "   " }), false);
  assert.equal(isFilled({ ...newOffer(), club: "FC X" }), true);
  assert.equal(isFilled({ ...newOffer(), salary: 900 }), true);
});

test("B210: invisible and direction-control characters are left out of the club name", () => {
  // A zero-width space alone is not a club name.
  for (const invisible of [
    "\u200b",
    "\u200b\u200f",
    "\u2066\u2069",
    "\ufeff",
    " \u202e ",
  ])
    assert.equal(isFilled({ ...newOffer(), club: invisible }), false);
  // Isolate and override characters can't break out of the page's isolation of the name.
  assert.equal(cleanClubName("\u2069\u202edlrow olleh"), "dlrow olleh");
  assert.equal(
    cleanClubName("\u202aSK\u200b Nordvik\u200e\u2066\u2067\u2068\u2069\u061c"),
    "SK Nordvik",
  );
  // Letters, accents and Arabic diacritics stay.
  assert.equal(
    cleanClubName("الأهلي Sacré-Cœur 北京国安"),
    "الأهلي Sacré-Cœur 北京国安",
  );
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

test("typed amounts: separators, currency, other digits, cents and limits", () => {
  for (const text of [
    "1800",
    " 1 800 € ",
    "1.800",
    "1,800",
    "1\u202f800",
    "1\u00a0800",
    "1'800",
    "1,800.50",
    "1.800,5",
    "1 800,00 €",
    "١٨٠٠",
    "١٬٨٠٠٫٥٠",
    "۱۸۰۰",
    "１８００",
    "１，８００",
    "€1,800",
  ])
    assert.equal(parseAmount(text, MAX_SALARY_EUR), 1800, text);
  assert.equal(parseAmount("", MAX_SALARY_EUR), 0);
  assert.equal(parseAmount("abc", MAX_SALARY_EUR), 0);
  assert.equal(parseAmount("0", MAX_SALARY_EUR), 0);
  assert.equal(parseAmount("1.5", MAX_SALARY_EUR), 1);
  assert.equal(parseAmount("2000000", MAX_SALARY_EUR), MAX_SALARY_EUR);
  assert.equal(parseAmount("1.800.000", MAX_SALARY_EUR), MAX_SALARY_EUR);
  assert.equal(parseAmount("9".repeat(400), MAX_SALARY_EUR), MAX_SALARY_EUR);
  // In CFA francs the limit is the same amount in francs.
  assert.equal(parseAmount("300 000 F CFA", MAX_SALARY_XOF), 300_000);
  assert.equal(parseAmount("9".repeat(400), MAX_SALARY_XOF), MAX_SALARY_XOF);
});

test("B204: typed amounts: only the first number, shorthands multiply, a minus is refused", () => {
  const cases: [string, number][] = [
    ["1800 € (12 mois)", 1800],
    ["1800€/mois", 1800],
    ["1800-2000", 1800],
    ["Salary - 1800", 1800],
    ["1.5k", 1500],
    ["1,5k", 1500],
    ["2k", 2000],
    ["2K", 2000],
    ["300k F", 300_000],
    ["300 mille", 300_000],
    ["300 mil", 300_000],
    ["300 Tausend", 300_000],
    ["300 тыс", 300_000],
    ["٣٠٠ ألف", 300_000],
    ["30万", 300_000],
    ["3千", 3000],
    ["1e6", MAX_SALARY_EUR],
    ["2 millions", MAX_SALARY_EUR],
    ["1800 euros", 1800],
    ["1800 mois", 1800],
    ["-1800", 0],
    ["−1800", 0],
    ["€ -1800", 0],
  ];
  for (const [text, expected] of cases)
    assert.equal(parseAmount(text, MAX_SALARY_EUR), expected, text);
  assert.equal(parseAmount("1,5 million", MAX_SALARY_XOF), 1_500_000);
});

test("B204: typed lengths: months, years and seasons in the 8 languages", () => {
  const cases: [string, number][] = [
    ["24", 24],
    ["24 mois", 24],
    ["٢٤", 24],
    ["99", MAX_MONTHS],
    ["1.5", 1],
    ["", 0],
    ["abc", 0],
    ["-5", 0],
    ["6 meses", 6],
    ["36个月", 36],
    ["5 years", 60],
    ["5years", 60],
    ["5-year", 60],
    ["5 ans", 60],
    ["5 années", 60],
    ["3 años", 36],
    ["3 anos", 36],
    ["2 Jahre", 24],
    ["3 года", 36],
    ["5 лет", 60],
    ["1 год", 12],
    ["3年", 36],
    ["3年合同", 36],
    ["٣ سنوات", 36],
    ["3 saisons", 36],
    ["2 seasons", 24],
    ["4 temporadas", 48],
    ["2 сезона", 24],
    ["2 مواسم", 24],
    ["1.5 years", 18],
    ["2,5 ans", 30],
    ["2 ans 6 mois", 30],
    ["1 an et 6 mois", 18],
    ["3年6个月", 42],
    ["2 years (24 months)", 24],
    ["18 mois (1 an et demi)", 18],
    ["10 years", MAX_MONTHS],
  ];
  for (const [text, expected] of cases)
    assert.equal(parseMonths(text), expected, text);
  // "5 years" is now a long contract for an under-18 (it was read as 5 months).
  assert.deepEqual(
    codes(
      scoreOffer(offer({ months: parseMonths("5 years") }), {
        minor: true,
        homeCountry: "FR",
      }).warnings,
    ),
    ["red:minor_long_contract"],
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
