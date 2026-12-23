// Run: node --test packages/shared/src/trainingRewards.test.ts   (Node 23.6+ runs TypeScript directly)
import assert from "node:assert/strict";
import { test } from "node:test";
import {
  cleanClubName,
  EUR_TO_XOF,
  parseAmount,
  xofToEur,
} from "./compareOffers.ts";
import {
  AGES,
  ageShare,
  clubKey,
  clubLabel,
  computeTrainingRewards,
  EXAMPLE_FEE,
  EXAMPLE_FEE_STATE,
  EXAMPLE_ROWS,
  feeAfter,
  FIRST_AGE,
  hasClubName,
  LAST_AGE,
  MAX_CLUB_NAME,
  MAX_FEE,
  MAX_FEE_EUR,
  MAX_ROWS,
  nextRowAges,
  readAgeText,
  SOLIDARITY_PERCENT,
} from "./trainingRewards.ts";
import type {
  FeeEvent,
  FeeState,
  TrainingRewardsResult,
  TrainingRow,
} from "./trainingRewards.ts";

const row = (club: string, from: number | null, to: number | null) => ({
  club,
  from,
  to,
});

/** Every number of a result is finite and never negative. */
function assertSane(r: TrainingRewardsResult) {
  const numbers = [
    r.fee,
    r.total,
    r.totalPercent,
    r.missingPercent,
    r.missingAmount,
    ...r.clubs.flatMap((c) => [c.years, c.percent, c.amount, ...c.ages]),
  ];
  for (const n of numbers) {
    assert.ok(Number.isFinite(n), `not finite: ${n}`);
    assert.ok(n >= 0, `negative: ${n}`);
  }
  assert.ok(r.totalPercent <= SOLIDARITY_PERCENT);
  assert.ok(r.totalPercent + r.missingPercent <= SOLIDARITY_PERCENT);
  for (const c of r.clubs) assert.ok(c.years <= AGES.length);
}

test("the design's example: €500,000, three clubs → €20,000 (4 % of the fee), ages 22 and 23 with no club", () => {
  const r = computeTrainingRewards(EXAMPLE_FEE, EXAMPLE_ROWS);
  assert.deepEqual(
    r.clubs.map((c) => [c.name, c.years, c.percent, c.amount]),
    [
      ["Académie Étoile d'Abidjan", 4, 1, 5000],
      ["AS Lagune", 3, 1.5, 7500],
      ["FC Rivière-Nord", 3, 1.5, 7500],
    ],
  );
  assert.equal(r.total, 20_000);
  assert.equal(r.totalPercent, 4);
  assert.deepEqual(r.missingAges, [22, 23]);
  assert.equal(r.missingPercent, 1);
  assert.equal(r.missingAmount, 5000);
  assert.deepEqual(r.overlapAges, []);
  assert.deepEqual(
    r.rows.map((c) => c.issue),
    [null, null, null],
  );
  // The F CFA line of the design: 13,119,140 F at the fixed parity.
  assert.equal(Math.round(r.total * EUR_TO_XOF), 13_119_140);
  assertSane(r);
});

test("FIFA RSTP Annexe 5: 5 % of 5 % a year for the 12th to 15th birthdays, 10 % of 5 % for the 16th to 23rd", () => {
  assert.equal(ageShare(12), 0.25);
  assert.equal(ageShare(15), 0.25);
  assert.equal(ageShare(16), 0.5);
  assert.equal(ageShare(23), 0.5);
  for (const age of [11, 24, 0, -12, 12.5, Number.NaN, Infinity])
    assert.equal(ageShare(age), 0, `age ${age}`);
  assert.equal(
    AGES.reduce((s, a) => s + ageShare(a), 0),
    SOLIDARITY_PERCENT,
  );
  assert.deepEqual(AGES, [12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23]);
  assert.equal(FIRST_AGE, 12);
  assert.equal(LAST_AGE, 23);
  assert.equal(MAX_ROWS, 12);
});

test("boundaries: 12 to 15 and 16 to 23 split exactly at the 16th birthday", () => {
  const r = computeTrainingRewards(1_000_000, [
    row("Young FC", 12, 15),
    row("Senior FC", 16, 23),
  ]);
  assert.deepEqual(
    r.clubs.map((c) => [c.name, c.years, c.percent, c.amount]),
    [
      ["Young FC", 4, 1, 10_000],
      ["Senior FC", 8, 4, 40_000],
    ],
  );
  assert.equal(r.total, 50_000);
  assert.equal(r.totalPercent, 5);
  assert.deepEqual(r.missingAges, []);
  assert.equal(r.missingAmount, 0);

  // One age each: 12, 15, 16 and 23.
  const single = computeTrainingRewards(100_000, [
    row("A", 12, 12),
    row("B", 15, 15),
    row("C", 16, 16),
    row("D", 23, 23),
  ]);
  assert.deepEqual(
    single.clubs.map((c) => [c.name, c.ages, c.percent, c.amount]),
    [
      ["A", [12], 0.25, 250],
      ["B", [15], 0.25, 250],
      ["C", [16], 0.5, 500],
      ["D", [23], 0.5, 500],
    ],
  );
  assert.deepEqual(single.missingAges, [13, 14, 17, 18, 19, 20, 21, 22]);
  assert.equal(single.missingPercent, 3.5);
  assertSane(single);
});

test("one club from 12 to 23: the whole 5 %", () => {
  const r = computeTrainingRewards(2_000_000, [row("Académie", 12, 23)]);
  assert.equal(r.clubs.length, 1);
  assert.equal(r.clubs[0].years, 12);
  assert.equal(r.totalPercent, 5);
  assert.equal(r.total, 100_000);
  assert.deepEqual(r.missingAges, []);
});

test("gaps: the ages between rows have no club entered", () => {
  const r = computeTrainingRewards(400_000, [
    row("A", 12, 13),
    row("B", 17, 18),
  ]);
  assert.deepEqual(r.missingAges, [14, 15, 16, 19, 20, 21, 22, 23]);
  // 14, 15: 0.25 each; 16, 19–23: 0.5 each.
  assert.equal(r.missingPercent, 3.5);
  assert.equal(r.missingAmount, 14_000);
  assert.equal(r.totalPercent + r.missingPercent, 5);
  assert.equal(r.total + r.missingAmount, 20_000);
});

test("overlapping rows of two different clubs: those ages count for nobody, both rows are told", () => {
  const r = computeTrainingRewards(1_000_000, [
    row("A", 12, 16),
    row("B", 15, 18),
  ]);
  assert.deepEqual(r.overlapAges, [15, 16]);
  assert.deepEqual(
    r.rows.map((c) => c.issue),
    ["overlap", "overlap"],
  );
  assert.deepEqual(
    r.clubs.map((c) => [c.name, c.ages]),
    [
      ["A", [12, 13, 14]],
      ["B", [17, 18]],
    ],
  );
  // Overlapping ages are neither owed nor "no club entered".
  assert.deepEqual(r.missingAges, [19, 20, 21, 22, 23]);
  assert.equal(r.totalPercent, 0.75 + 1);
  assert.equal(r.total, 17_500);
  assertSane(r);

  // A row inside another one: every age of the inner row is in conflict.
  const inner = computeTrainingRewards(1_000_000, [
    row("A", 12, 23),
    row("B", 14, 14),
  ]);
  assert.deepEqual(inner.overlapAges, [14]);
  assert.deepEqual(
    inner.clubs.map((c) => c.years),
    [11],
  );
  assert.deepEqual(
    inner.rows.map((c) => c.issue),
    ["overlap", "overlap"],
  );
});

test("the same club typed twice (or with other case and spaces) counts each age once, without warning", () => {
  const r = computeTrainingRewards(1_000_000, [
    row("AS Lagune", 12, 16),
    row("  as   LAGUNE ", 15, 18),
    row("ＡＳ Lagune", 18, 19),
  ]);
  assert.deepEqual(r.overlapAges, []);
  assert.deepEqual(
    r.rows.map((c) => c.issue),
    [null, null, null],
  );
  assert.equal(r.clubs.length, 1);
  assert.equal(r.clubs[0].name, "AS Lagune");
  assert.deepEqual(r.clubs[0].ages, [12, 13, 14, 15, 16, 17, 18, 19]);
  assert.equal(r.clubs[0].years, 8);
  assert.equal(r.clubs[0].percent, 1 + 2);
  assert.equal(clubKey("ＡＳ  Lagune"), clubKey("as lagune"));
});

test("more seasons than possible: repeated and overlapping rows never count more than 12 years or 5 %", () => {
  const same = computeTrainingRewards(1_000_000, [
    row("A", 12, 23),
    row("A", 12, 23),
    row("a", 10, 30),
  ]);
  assert.equal(same.clubs.length, 1);
  assert.equal(same.clubs[0].years, 12);
  assert.equal(same.totalPercent, 5);
  assert.equal(same.total, 50_000);

  const many: TrainingRow[] = [];
  for (let i = 0; i < 40; i++)
    many.push(row(`Club ${i % 7}`, 12 + (i % 5), 23));
  const r = computeTrainingRewards(1_000_000, many);
  assertSane(r);
  assert.ok(r.totalPercent + r.missingPercent <= 5);

  const all = computeTrainingRewards(1_000_000, [
    row("A", 12, 23),
    row("B", 12, 23),
  ]);
  assert.deepEqual(all.overlapAges, AGES);
  assert.deepEqual(all.clubs, []);
  assert.equal(all.total, 0);
  assert.equal(all.totalPercent, 0);
  assert.deepEqual(all.missingAges, []);
});

test("invalid rows: reversed, out of range, incomplete; partly outside counts the ages from 12 to 23", () => {
  const r = computeTrainingRewards(1_000_000, [
    row("Reversed FC", 18, 16),
    row("Too young FC", 8, 11),
    row("Too old FC", 24, 30),
    row("Half FC", 16, null),
    row("Other half FC", null, 17),
    row("Early FC", 10, 13),
    row("Late FC", 22, 27),
  ]);
  assert.deepEqual(
    r.rows.map((c) => [c.issue, c.partlyOutside]),
    [
      ["reversed", false],
      ["out_of_range", false],
      ["out_of_range", false],
      ["incomplete", false],
      ["incomplete", false],
      [null, true],
      [null, true],
    ],
  );
  assert.deepEqual(
    r.clubs.map((c) => [c.name, c.ages]),
    [
      ["Early FC", [12, 13]],
      ["Late FC", [22, 23]],
    ],
  );
  assert.deepEqual(r.missingAges, [14, 15, 16, 17, 18, 19, 20, 21]);
  assertSane(r);
});

test("a row with no club name: its ages have no club entered; an empty row is no error", () => {
  const r = computeTrainingRewards(1_000_000, [
    row("", 12, 15),
    row("   ", null, null),
    row("A", 16, 23),
    row("\u200B\u200F", 16, 17),
    row("—", 18, 18),
  ]);
  assert.deepEqual(
    r.rows.map((c) => c.issue),
    ["no_club", null, null, "no_club", "no_club"],
  );
  // Nameless rows never make an overlap with a named one.
  assert.deepEqual(r.overlapAges, []);
  assert.deepEqual(r.missingAges, [12, 13, 14, 15]);
  assert.equal(r.clubs.length, 1);
  // A club name without ages asks for them.
  assert.equal(
    computeTrainingRewards(1, [row("A", null, null)]).rows[0].issue,
    "incomplete",
  );
  assert.equal(hasClubName("FC 1"), true);
  assert.equal(hasClubName("1"), true);
  assert.equal(hasClubName("…-"), false);
  assert.equal(hasClubName("\u200B"), false);
});

test("fee 0, missing or negative: shares in percent, every amount 0", () => {
  for (const fee of [0, -500_000, Number.NaN, -Infinity, Infinity]) {
    const r = computeTrainingRewards(fee, EXAMPLE_ROWS);
    assert.equal(r.fee, 0, `fee ${fee}`);
    assert.equal(r.total, 0);
    assert.equal(r.totalPercent, 4);
    assert.ok(r.clubs.every((c) => c.amount === 0));
    assert.equal(r.missingAmount, 0);
    assertSane(r);
  }
});

test("huge fee: counted up to MAX_FEE, exact and never NaN", () => {
  const r = computeTrainingRewards(1e20, [row("A", 12, 23)]);
  assert.equal(r.fee, MAX_FEE);
  assert.equal(r.total, MAX_FEE * 0.05);
  assertSane(r);

  // The page's typing limit in euros (a billion) and the same limit in CFA francs.
  const eur = computeTrainingRewards(MAX_FEE_EUR, EXAMPLE_ROWS);
  assert.equal(eur.total, 40_000_000);
  const xofLimit = Math.round(MAX_FEE_EUR * EUR_TO_XOF);
  const xof = computeTrainingRewards(xofLimit, [row("A", 12, 23)], {
    decimals: 0,
  });
  assert.equal(xof.total, Math.round(xofLimit * 0.05));
  assert.ok(xofLimit < MAX_FEE);
});

test("decimals: cents in euros, whole francs in F CFA, and the table always adds up to the total", () => {
  // 0.25 % of €1,001 = €2.5025 → €2.50.
  const small = computeTrainingRewards(1001, [
    row("A", 12, 12),
    row("B", 13, 13),
    row("C", 16, 16),
  ]);
  assert.deepEqual(
    small.clubs.map((c) => c.amount),
    [2.5, 2.5, 5.01],
  );
  assert.equal(small.total, 10.01);
  assert.equal(
    small.total,
    small.clubs.reduce((s, c) => Math.round((s + c.amount) * 100) / 100, 0),
  );

  const xof = computeTrainingRewards(
    1001,
    [row("A", 12, 12), row("C", 16, 16)],
    {
      decimals: 0,
    },
  );
  assert.deepEqual(
    xof.clubs.map((c) => c.amount),
    [3, 5],
  );
  assert.equal(xof.total, 8);

  // Odd fees: the sum of the rounded amounts is the total, to the cent.
  for (const fee of [333_333, 1_234_567.89, 99.99, 7]) {
    const r = computeTrainingRewards(fee, [
      row("A", 12, 14),
      row("B", 15, 17),
      row("C", 18, 23),
    ]);
    const sum = r.clubs.reduce((s, c) => s + Math.round(c.amount * 100), 0);
    assert.equal(Math.round(r.total * 100), sum, `fee ${fee}`);
    assertSane(r);
  }

  // Ages with decimals count as the whole year reached.
  const ages = computeTrainingRewards(100_000, [row("A", 12.9, 15.2)]);
  assert.deepEqual(ages.clubs[0].ages, [12, 13, 14, 15]);
});

test("typed numbers are read like the salary on Compare offers: Arabic-Indic digits, spaces, cents, a minus refused", () => {
  // The page reads the fee and the ages with compareOffers.ts parseAmount.
  assert.equal(parseAmount("٥٠٠٠٠٠", MAX_FEE_EUR), 500_000);
  assert.equal(parseAmount("500 000 €", MAX_FEE_EUR), 500_000);
  assert.equal(parseAmount("500.000,50", MAX_FEE_EUR), 500_000);
  assert.equal(parseAmount("1.5m", MAX_FEE_EUR), 1_500_000);
  assert.equal(parseAmount("2 millions", MAX_FEE_EUR), 2_000_000);
  assert.equal(parseAmount("-500000", MAX_FEE_EUR), 0);
  assert.equal(parseAmount("999999999999", MAX_FEE_EUR), MAX_FEE_EUR);
  assert.equal(parseAmount("١٢", 999), 12);
  assert.equal(parseAmount("١٥ سنة", 999), 15);
  assert.equal(parseAmount("１６", 999), 16);
  assert.equal(parseAmount("12.5", 999), 12);

  const r = computeTrainingRewards(parseAmount("٥٠٠٠٠٠", MAX_FEE_EUR), [
    row("أكاديمية", parseAmount("١٢", 999), parseAmount("١٥", 999)),
  ]);
  assert.equal(r.total, 5000);

  // A fee typed in CFA francs is computed in francs; its euro line uses the fixed parity. Each club's amount is rounded
  // to the franc (1.5 % of 327,978,500 F = 4,919,677.5 F → 4,919,678 F) and the total is their sum.
  const fcfa = computeTrainingRewards(
    parseAmount("327 978 500 F CFA", 1e12),
    EXAMPLE_ROWS,
    { decimals: 0 },
  );
  assert.deepEqual(
    fcfa.clubs.map((c) => c.amount),
    [3_279_785, 4_919_678, 4_919_678],
  );
  assert.equal(fcfa.total, 13_119_141);
  assert.equal(xofToEur(fcfa.total), 20_000);
});

test("club names: invisible and direction characters left out, spaces collapsed (cleanClubName agrees)", () => {
  assert.equal(clubLabel("  AS\u202E Lagune \u200B "), "AS Lagune");
  assert.equal(
    clubLabel("FC\u2067 Rivière"),
    cleanClubName("FC\u2067 Rivière").trim(),
  );
  const r = computeTrainingRewards(100_000, [
    row("FC\u202E Nord\u2066", 12, 13),
  ]);
  assert.equal(r.clubs[0].name, "FC Nord");
  assert.equal(MAX_CLUB_NAME, 80);
});

test("clubs are listed in the order of their first age, whatever the row order", () => {
  const r = computeTrainingRewards(100_000, [
    row("Late", 20, 23),
    row("Early", 12, 14),
    row("Middle", 15, 19),
  ]);
  assert.deepEqual(
    r.clubs.map((c) => c.name),
    ["Early", "Middle", "Late"],
  );
});

test("Add a club: the new row takes the first ages no row covers yet", () => {
  assert.deepEqual(nextRowAges([]), { from: 12, to: 23 });
  assert.deepEqual(nextRowAges(EXAMPLE_ROWS), { from: 22, to: 23 });
  assert.deepEqual(nextRowAges([row("A", 12, 15), row("B", 19, 21)]), {
    from: 16,
    to: 18,
  });
  assert.deepEqual(nextRowAges([row("A", 12, 23)]), { from: null, to: null });
  // Rows without a name, reversed or incomplete rows: only whole typed ranges count as covered.
  assert.deepEqual(nextRowAges([row("", 12, 13), row("B", 20, 14)]), {
    from: 14,
    to: 23,
  });
  assert.deepEqual(nextRowAges([row("A", 10, 30)]), { from: null, to: null });
});

test("never NaN or negative, whatever the input", () => {
  const weird: TrainingRow[] = [
    row("A", Number.NaN, 15),
    row("B", 12, Number.NaN),
    row("C", -Infinity, Infinity),
    row("D", Number.MAX_SAFE_INTEGER, 12),
    row("E", -5, 13),
  ];
  for (const fee of [Number.NaN, -1, 0, 1, 1e9, 1e30]) {
    for (const decimals of [0, 2, Number.NaN, -3, 99]) {
      assertSane(computeTrainingRewards(fee, weird, { decimals }));
    }
  }
});

test("B219: a negative age is no age (the row asks for both ages), other ages read as typed", () => {
  const read = (text: string) => readAgeText(text, (t) => parseAmount(t, 999));
  for (const text of ["-12", " -12", "−12", "- 12", "－１２", "﹣12"])
    assert.equal(read(text), null, text);
  for (const text of ["", "  ", "abc", "-"])
    assert.equal(read(text), null, text);
  assert.equal(read("12"), 12);
  assert.equal(read("١٢"), 12);
  assert.equal(read("１２"), 12);
  assert.equal(read("12 ans"), 12);
  assert.equal(read("12.9"), 12);
  // A minus after the number is not a negative age ("12-15" typed in one field: the first number counts).
  assert.equal(read("12-15"), 12);
  // The tester's repro: from "-12" to "15" counts nothing and asks for both ages (it counted 12–15, €5,000).
  const r = computeTrainingRewards(500_000, [
    { club: "A", from: read("-12"), to: read("15") },
  ]);
  assert.equal(r.rows[0]?.issue, "incomplete");
  assert.equal(r.total, 0);
});

test("B217: the example fee stays an example until typed in (a currency change is no fee), Fill in empties it", () => {
  const run = (...events: FeeEvent[]): FeeState =>
    events.reduce(feeAfter, EXAMPLE_FEE_STATE);
  assert.deepEqual(EXAMPLE_FEE_STATE, {
    text: String(EXAMPLE_FEE),
    typed: false,
  });
  // The verifier's repro: "F CFA" first, then "Fill in from My career" (it kept 500000: €2,500 for the own academy).
  assert.deepEqual(run({ type: "currency" }, { type: "fill" }), {
    text: "",
    typed: false,
  });
  // F CFA then back to € (it showed €2,500 from the example, with no "Example" tag).
  assert.equal(
    run({ type: "currency" }, { type: "currency" }, { type: "fill" }).text,
    "",
  );
  // The original repro (nothing touched), and focusing then leaving the fee (tidy writes the same number back).
  assert.equal(run({ type: "fill" }).text, "");
  assert.equal(
    run({ type: "tidy", text: String(EXAMPLE_FEE) }, { type: "fill" }).text,
    "",
  );
  // A fee the player typed stays, before or after a currency change, also typed between two "Fill in".
  assert.equal(
    run({ type: "type", text: "300000" }, { type: "fill" }).text,
    "300000",
  );
  assert.equal(
    run(
      { type: "currency" },
      { type: "type", text: "2 000 000" },
      { type: "fill" },
    ).text,
    "2 000 000",
  );
  assert.equal(
    run(
      { type: "fill" },
      { type: "type", text: "200000" },
      { type: "currency" },
      { type: "fill" },
    ).text,
    "200000",
  );
  // Typing the example's own number is typing a fee; clearing the field and filling in keeps it empty.
  assert.equal(
    run({ type: "type", text: String(EXAMPLE_FEE) }, { type: "fill" }).text,
    String(EXAMPLE_FEE),
  );
  assert.deepEqual(run({ type: "type", text: "" }, { type: "fill" }), {
    text: "",
    typed: true,
  });
  // Leaving the field writes back the number that counts and never counts as typing.
  assert.deepEqual(
    run({ type: "type", text: "1.5m" }, { type: "tidy", text: "1500000" }),
    {
      text: "1500000",
      typed: true,
    },
  );
});
