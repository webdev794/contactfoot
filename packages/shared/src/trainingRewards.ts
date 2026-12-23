// Data › FIFA training rewards: the solidarity contribution owed to the clubs that trained a player when the player is
// transferred (the prototype's renderSolid, checked against FIFA's Regulations on the Status and Transfer of Players,
// January 2025 edition, Annexe 5 article 1). The one place for the calculation: the page
// (backend/resources/js/pages/training-rewards) only shows it. It runs in the browser only: nothing typed is sent to
// the server or stored (no endpoint, nothing to export or erase).
//
// The rule: when a professional moves during a contract, 5% of the transfer compensation (training compensation not
// included) is shared among the clubs the player was registered with in the calendar years of the 12th to 23rd
// birthdays: 5% of that 5% (0.25% of the fee) for each year from the 12th to the 15th birthday, 10% of it (0.5% of the
// fee) for each year from the 16th to the 23rd. FIFA counts the time registered pro rata; this calculator is
// simplified by whole years: one row per club, "from age 12 to 15" = the calendar years of the 12th to 15th birthdays.
//
// Self-contained (no imports) so `node --test` can run trainingRewards.test.ts directly. Typed numbers are read by the
// page with compareOffers.ts parseAmount (same reading as the salary on "Compare offers": Arabic-Indic digits, "1.5m",
// a minus refused…) and the club names cleaned with its cleanClubName.

/** Share of the transfer fee that goes to the training clubs, in percent (Annexe 5, art. 1.1). */
export const SOLIDARITY_PERCENT = 5;

/** First and last age counted: the calendar years of the 12th and 23rd birthdays. */
export const FIRST_AGE = 12;
export const LAST_AGE = 23;

/** Last age of the lower rate: the years of the 12th to 15th birthdays get 5% of the 5%, later ones 10% of it. */
export const LAST_YOUNG_AGE = 15;

/** Every age counted, in order (12 to 23: twelve years). */
export const AGES: readonly number[] = Array.from(
  { length: LAST_AGE - FIRST_AGE + 1 },
  (_, i) => FIRST_AGE + i,
);

/** At most one row per age: twelve rows. */
export const MAX_ROWS = AGES.length;

/** Longest club name typed. */
export const MAX_CLUB_NAME = 80;

/** Highest transfer fee the page accepts, in euros (a typing limit, far above any real fee). */
export const MAX_FEE_EUR = 1_000_000_000;

/**
 * Highest fee the calculation itself counts, in any currency (the same limit typed in CFA francs is about 656 billion):
 * keeps the amounts exact in JavaScript numbers.
 */
export const MAX_FEE = 1_000_000_000_000;

/**
 * Share of the fee, in percent, for the calendar year of a birthday: 0.25 (5% of 5%) from 12 to 15, 0.5 (10% of 5%)
 * from 16 to 23, 0 for any other age.
 */
export function ageShare(age: number): number {
  if (!Number.isInteger(age) || age < FIRST_AGE || age > LAST_AGE) return 0;
  return ((age <= LAST_YOUNG_AGE ? 5 : 10) * SOLIDARITY_PERCENT) / 100;
}

/** One row of the player's training history as typed: ages are whole years (null: not typed). */
export interface TrainingRow {
  club: string;
  from: number | null;
  to: number | null;
}

/**
 * What is wrong with a row (the first that applies). A row with an issue other than "overlap" counts nothing;
 * "overlap" rows count their other ages.
 * - incomplete: an age is missing (a row with nothing typed at all is just empty: no issue);
 * - reversed: the first age is higher than the second;
 * - out_of_range: no age of the row is between 12 and 23;
 * - no_club: ages without a club name (they count as ages with no club entered);
 * - overlap: some of its ages are also entered for another club (those ages count for nobody until corrected).
 */
export type RowIssue =
  | "incomplete"
  | "reversed"
  | "out_of_range"
  | "no_club"
  | "overlap";

export interface RowCheck {
  issue: RowIssue | null;
  /** Some ages of the row are outside 12–23: they are left out, the others count. */
  partlyOutside: boolean;
}

/** One club's share, in the table. */
export interface ClubShare {
  /** The club's name as first typed (spaces trimmed). */
  name: string;
  /** Ages counted for this club (calendar years of those birthdays), ascending. */
  ages: number[];
  /** Number of years counted. */
  years: number;
  /** Share of the fee, in percent. */
  percent: number;
  /** Fee × percent / 100, rounded to the currency's decimals. */
  amount: number;
}

export interface TrainingRewardsResult {
  /** The fee counted (0 for a negative, missing or not finite fee, at most MAX_FEE). */
  fee: number;
  /** Clubs with at least one year counted, in the order of their first age. */
  clubs: ClubShare[];
  /** Share of the fee owed to the clubs entered, in percent (5 when every age from 12 to 23 has one club). */
  totalPercent: number;
  /** Sum of the clubs' amounts. */
  total: number;
  /** Ages from 12 to 23 with no club entered: their share cannot be claimed until the club is identified. */
  missingAges: number[];
  missingPercent: number;
  missingAmount: number;
  /** Ages entered for two different clubs: not counted until each age has one club. */
  overlapAges: number[];
  /** The check of each row, in the order given. */
  rows: RowCheck[];
}

export interface TrainingRewardsOptions {
  /** Decimals of the currency: 2 for euros (the default), 0 for CFA francs. */
  decimals?: number;
}

// Invisible and direction-control characters (as compareOffers.ts cleanClubName): a name made only of them is no name.
const INVISIBLE =
  /[\u00AD\u034F\u061C\u115F\u1160\u17B4\u17B5\u180B-\u180F\u200B-\u200F\u202A-\u202E\u2060-\u206F\u3164\uFEFF\uFFA0]/gu;

/** The club's name as shown: invisible characters left out, spaces trimmed and collapsed. */
export function clubLabel(club: string): string {
  return club.replace(INVISIBLE, "").replace(/\s+/gu, " ").trim();
}

/** A club name counts once it has a letter or a digit ("-", "…" or invisible characters alone are no name). */
export function hasClubName(club: string): boolean {
  return /[\p{L}\p{N}]/u.test(clubLabel(club));
}

/** Two rows name the same club when their names match without case, spaces or look-alike width ("AS  lagune"). */
export function clubKey(club: string): string {
  return clubLabel(club).normalize("NFKC").toLowerCase();
}

// A minus sign (ASCII, U+2212, small and full-width) with only spaces between it and the first digit.
const MINUS_BEFORE_DIGIT = /[-\u2212\uFE63\uFF0D]\s*$/u;

/**
 * An age as typed in a row field ("12", "١٢", "１２", "12 ans"), read with `readNumber` (the page passes compareOffers.ts
 * parseAmount): null when no digit is typed or when the age is negative ("-12" is no age: the row then asks for both
 * ages, B219; parseAmount alone reads a minus as 0, which counted the row from 12).
 */
export function readAgeText(
  text: string,
  readNumber: (text: string) => number,
): number | null {
  const digit = /\p{Nd}/u.exec(text);
  if (!digit || MINUS_BEFORE_DIGIT.test(text.slice(0, digit.index)))
    return null;
  return readNumber(text);
}

/** A typed age as a whole number: null when not typed or not a number, decimals dropped (12.9 → 12). */
function wholeAge(age: number | null | undefined): number | null {
  if (age === null || age === undefined || Number.isNaN(age)) return null;
  return Number.isFinite(age) ? Math.floor(age) : age;
}

/** Fee × percent / 100 in the currency's smallest unit, so that the table always adds up to the total. */
function amountOf(fee: number, percent: number, decimals: number): number {
  const unit = 10 ** decimals;
  return Math.round((fee * unit * percent) / 100) / unit;
}

/** Sum of the shares of some ages, in percent (exact: every share is a multiple of 0.25). */
const percentOf = (ages: readonly number[]) =>
  ages.reduce((sum, age) => sum + ageShare(age), 0);

/**
 * The solidarity contribution owed to each club entered, by whole years (prototype renderSolid, FIFA RSTP Annexe 5).
 * Rows that are incomplete, reversed or entirely outside 12–23 count nothing; ages typed for two different clubs count
 * for nobody (in this calculation each year goes to one club); the same club typed twice counts each age once.
 */
export function computeTrainingRewards(
  fee: number,
  rows: readonly TrainingRow[],
  options: TrainingRewardsOptions = {},
): TrainingRewardsResult {
  const decimals = Math.min(
    4,
    Math.max(0, Math.floor(options.decimals ?? 2) || 0),
  );
  const counted = Number.isFinite(fee) && fee > 0 ? Math.min(fee, MAX_FEE) : 0;

  // First pass: the ages each row covers between 12 and 23, and the clubs named for each age.
  const checks: RowCheck[] = [];
  const covered: (number[] | null)[] = [];
  const clubsByAge = new Map<number, Set<string>>();
  const names = new Map<string, string>();
  rows.forEach((row) => {
    const from = wholeAge(row.from);
    const to = wholeAge(row.to);
    const named = hasClubName(row.club);
    let issue: RowIssue | null = null;
    let partlyOutside = false;
    let ages: number[] | null = null;
    if (from === null || to === null) {
      issue = from === null && to === null && !named ? null : "incomplete";
    } else if (from > to) {
      issue = "reversed";
    } else if (to < FIRST_AGE || from > LAST_AGE) {
      issue = "out_of_range";
    } else {
      partlyOutside = from < FIRST_AGE || to > LAST_AGE;
      ages = AGES.filter((age) => age >= from && age <= to);
      if (!named) issue = "no_club";
    }
    checks.push({ issue, partlyOutside });
    covered.push(issue === null && ages ? ages : null);
    if (issue === null && ages) {
      const key = clubKey(row.club);
      if (!names.has(key)) names.set(key, clubLabel(row.club));
      for (const age of ages) {
        const set = clubsByAge.get(age) ?? new Set<string>();
        set.add(key);
        clubsByAge.set(age, set);
      }
    }
  });

  // Second pass: each age goes to its one club; two different clubs on one age: nobody, and both rows are told.
  const overlapAges = AGES.filter(
    (age) => (clubsByAge.get(age)?.size ?? 0) > 1,
  );
  const missingAges = AGES.filter((age) => !clubsByAge.has(age));
  covered.forEach((ages, i) => {
    if (ages?.some((age) => overlapAges.includes(age)))
      checks[i] = { ...checks[i], issue: "overlap" };
  });

  const agesByClub = new Map<string, number[]>();
  for (const age of AGES) {
    const set = clubsByAge.get(age);
    if (!set || set.size !== 1) continue;
    const [key] = set;
    agesByClub.set(key, [...(agesByClub.get(key) ?? []), age]);
  }
  // Map order is the order of each club's first age (AGES is ascending).
  const clubs: ClubShare[] = [...agesByClub].map(([key, ages]) => {
    const percent = percentOf(ages);
    return {
      name: names.get(key) ?? "",
      ages,
      years: ages.length,
      percent,
      amount: amountOf(counted, percent, decimals),
    };
  });

  const unit = 10 ** decimals;
  const total =
    Math.round(clubs.reduce((sum, c) => sum + c.amount * unit, 0)) / unit;
  const missingPercent = percentOf(missingAges);
  return {
    fee: counted,
    clubs,
    totalPercent: clubs.reduce((sum, c) => sum + c.percent, 0),
    total,
    missingAges,
    missingPercent,
    missingAmount: amountOf(counted, missingPercent, decimals),
    overlapAges,
    rows: checks,
  };
}

/**
 * Ages for a row added with "Add a club": the first run of ages from 12 to 23 that no row covers yet ("12 to 15" and
 * "19 to 21" → 16 to 18), whole ages typed in any row count as covered; every age covered → no ages.
 */
export function nextRowAges(rows: readonly TrainingRow[]): {
  from: number | null;
  to: number | null;
} {
  const covered = new Set<number>();
  for (const row of rows) {
    const from = wholeAge(row.from);
    const to = wholeAge(row.to);
    if (from === null || to === null || from > to) continue;
    for (const age of AGES) if (age >= from && age <= to) covered.add(age);
  }
  const first = AGES.find((age) => !covered.has(age));
  if (first === undefined) return { from: null, to: null };
  let last = first;
  while (last < LAST_AGE && !covered.has(last + 1)) last++;
  return { from: first, to: last };
}

/** The design's starting example (prototype): a €500,000 fee and three clubs, tagged "Example" until changed. */
export const EXAMPLE_FEE = 500_000;

export const EXAMPLE_ROWS: readonly TrainingRow[] = [
  { club: "Académie Étoile d'Abidjan", from: 12, to: 15 },
  { club: "AS Lagune", from: 16, to: 18 },
  { club: "FC Rivière-Nord", from: 19, to: 21 },
];

/**
 * The fee field as typed (B217). `typed` is set only by typing in the fee field: until then the fee is the design's
 * example, whatever the currency (choosing F CFA first is not typing a fee). "Fill in from My career" empties a fee
 * that is still the example, so a player's own clubs never get amounts from a fee nobody typed; a typed fee stays.
 */
export interface FeeState {
  text: string;
  typed: boolean;
}

export const EXAMPLE_FEE_STATE: FeeState = {
  text: String(EXAMPLE_FEE),
  typed: false,
};

/**
 * What changes the fee field: typing in it, leaving it (the number that counts is written back: not typing), the
 * currency choice next to it, and "Fill in from My career".
 */
export type FeeEvent =
  | { type: "type"; text: string }
  | { type: "tidy"; text: string }
  | { type: "currency" }
  | { type: "fill" };

/** The fee field after an event (the page's reducer). */
export function feeAfter(state: FeeState, event: FeeEvent): FeeState {
  switch (event.type) {
    case "type":
      return { text: event.text, typed: true };
    case "tidy":
      return event.text === state.text ? state : { ...state, text: event.text };
    case "currency":
      return state;
    case "fill":
      return state.typed || state.text === ""
        ? state
        : { text: "", typed: false };
  }
}
