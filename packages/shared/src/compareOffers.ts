// Data › Compare offers: a rule-based comparison of up to three job or trial offers a player received (the prototype's
// coEval), labelled "not AI" on the page (Q15). The one place for the score, the warnings and the strongest offer: the
// page (backend/resources/js/pages/compare-offers) only shows them. It runs in the browser only: what the player types
// is never sent to the server or stored (no endpoint, nothing to export or erase).
// Warnings are codes, translated in the apps: compare_offers.warnings.<code>.
// Self-contained (no imports) so `node --test` can run compareOffers.test.ts directly.

/** At most three offers side by side (prototype). */
export const MAX_OFFERS = 3;

/** Longest length the page accepts, in months (prototype field limit). */
export const MAX_MONTHS = 72;

/** Highest net salary per month the page accepts, in euros (a typing limit, far above the salary cap of the score). */
export const MAX_SALARY_EUR = 1_000_000;

/** Fixed parity of the CFA franc (XOF, XAF) to the euro, as on "My estimated value". */
export const EUR_TO_XOF = 655.957;

/**
 * Points of each league level: the code list value_league_levels of "My estimated value", in the same order, 6 points
 * a step (prototype: lvl × 6). compareOffers.test.ts checks the keys against packages/shared/src/codes.
 */
export const LEAGUE_LEVEL_POINTS: Readonly<Record<string, number>> = {
  local_amateur: 0,
  african_second_tier: 6,
  african_top_flight: 12,
  europe_second_tier: 18,
  europe_top_flight: 24,
};

/**
 * The prototype's figures. Score = salary (up to 40 points, all of them from €5,000 a month) + league level (0–24)
 * + housing 8 + flights 5 + written contract 10 + length (up to 10 points, all of them from 36 months): 97 at most.
 * Warnings: low salary under €500 a month, very long contract over 48 months (adults), more than 36 months for an
 * under-18 (FIFA RSTP art. 18.2: three years at most with a new club).
 */
export const SCORE_RULES = {
  salaryCap: 5000,
  salaryPoints: 40,
  housingPoints: 8,
  flightsPoints: 5,
  writtenContractPoints: 10,
  lengthCap: 36,
  lengthPoints: 10,
  lowSalary: 500,
  veryLongMonths: 48,
  minorMaxMonths: 36,
} as const;

/** One offer as the player described it. */
export interface ComparedOffer {
  /** Club name as typed (free text: the page also runs the scam checker on it). */
  club: string;
  /** Country code (codes/countries.json), "" when not given. */
  country: string;
  /** Net salary per month in euros, 0 when not given. */
  salary: number;
  /** Length in months, 0 when not given. */
  months: number;
  /** Code of value_league_levels. */
  level: string;
  housing: boolean;
  flights: boolean;
  writtenContract: boolean;
  askedForMoney: boolean;
}

export type OfferWarningCode =
  | "asked_for_money"
  | "no_written_contract"
  | "minor_long_contract"
  | "minor_abroad"
  | "low_salary"
  | "no_housing"
  | "very_long_contract";

/** red: a serious warning (the offer is never the strongest); amber: something to check. */
export type OfferWarningLevel = "red" | "amber";

export interface OfferWarning {
  code: OfferWarningCode;
  level: OfferWarningLevel;
}

export interface OfferResult {
  /** 0–100 (97 at most), rounded; always 0 when the player is asked for money. */
  score: number;
  /** In rule order: red warnings first. */
  warnings: OfferWarning[];
  /** At least one red warning. */
  red: boolean;
}

export interface CompareContext {
  /** "I am under 18" is ticked: the FIFA rules on minors apply. */
  minor: boolean;
  /** The player's own country when known (residence, else origin): an offer in another country is a move abroad. */
  homeCountry?: string | null;
}

/** Which offer the page names as the strongest (prototype: the best score among offers without a red warning). */
export type Strongest =
  | { kind: "offer"; index: number; score: number }
  /** Every filled-in offer has a red warning: "Don't sign anything yet." */
  | { kind: "all_red" }
  /** Nothing to compare yet (only empty offers). */
  | { kind: "none_filled" };

const clamp = (n: number, min: number, max: number) =>
  Number.isNaN(n) ? min : Math.min(max, Math.max(min, n));

/** Score and warnings of one offer (prototype coEval, with the FIFA rules on minors). */
export function scoreOffer(
  offer: ComparedOffer,
  context: CompareContext,
): OfferResult {
  const r = SCORE_RULES;
  const salary = clamp(offer.salary, 0, MAX_SALARY_EUR);
  const months = clamp(offer.months, 0, MAX_MONTHS);

  let score =
    (Math.min(salary, r.salaryCap) / r.salaryCap) * r.salaryPoints +
    (LEAGUE_LEVEL_POINTS[offer.level] ?? 0) +
    (offer.housing ? r.housingPoints : 0) +
    (offer.flights ? r.flightsPoints : 0) +
    (offer.writtenContract ? r.writtenContractPoints : 0) +
    (Math.min(months, r.lengthCap) / r.lengthCap) * r.lengthPoints;

  const warnings: OfferWarning[] = [];
  const red = (code: OfferWarningCode) => warnings.push({ code, level: "red" });
  const amber = (code: OfferWarningCode) =>
    warnings.push({ code, level: "amber" });

  // Asked to pay always wins: a real club never asks a player for money.
  if (offer.askedForMoney) {
    red("asked_for_money");
    score = 0;
  }
  if (!offer.writtenContract) red("no_written_contract");
  if (context.minor && months > r.minorMaxMonths) red("minor_long_contract");
  if (context.minor && isAbroad(offer.country, context.homeCountry))
    red("minor_abroad");
  if (salary > 0 && salary < r.lowSalary) amber("low_salary");
  if (!offer.housing) amber("no_housing");
  // For an under-18 the red FIFA warning above already covers a long contract (prototype).
  if (!context.minor && months > r.veryLongMonths) amber("very_long_contract");

  return {
    score: Math.round(score),
    warnings,
    red: warnings.some((w) => w.level === "red"),
  };
}

/** A club in another country than the player's own (both known). */
export function isAbroad(
  country: string,
  homeCountry: string | null | undefined,
): boolean {
  return !!country && !!homeCountry && country !== homeCountry;
}

/** An offer counts once it has a club name or a salary: a new, empty column is never "the strongest". */
export function isFilled(offer: ComparedOffer): boolean {
  return offer.club.trim() !== "" || offer.salary > 0;
}

/** Every offer's result and the strongest one (ties: the first). */
export function compareOffers(
  offers: readonly ComparedOffer[],
  context: CompareContext,
): { results: OfferResult[]; strongest: Strongest } {
  const results = offers.map((offer) => scoreOffer(offer, context));
  let best: { index: number; score: number } | null = null;
  let filled = 0;
  for (let index = 0; index < offers.length; index++) {
    if (!isFilled(offers[index])) continue;
    filled++;
    const { red, score } = results[index];
    if (!red && (best === null || score > best.score)) best = { index, score };
  }
  const strongest: Strongest = best
    ? { kind: "offer", ...best }
    : filled > 0
      ? { kind: "all_red" }
      : { kind: "none_filled" };
  return { results, strongest };
}

/** A new, empty offer (prototype defaults: 12 months, African top flight, written contract ticked). */
export function newOffer(): ComparedOffer {
  return {
    club: "",
    country: "",
    salary: 0,
    months: 12,
    level: "african_top_flight",
    housing: false,
    flights: false,
    writtenContract: true,
    askedForMoney: false,
  };
}

/** The design's two starting offers (prototype), shown tagged "Example" until the player changes them. */
export const EXAMPLE_OFFERS: readonly ComparedOffer[] = [
  {
    club: "SK Nordvik",
    country: "NO",
    salary: 1800,
    months: 24,
    level: "europe_second_tier",
    housing: true,
    flights: true,
    writtenContract: true,
    askedForMoney: false,
  },
  {
    club: "FC Atlantique",
    country: "",
    salary: 3500,
    months: 60,
    level: "europe_second_tier",
    housing: false,
    flights: false,
    writtenContract: false,
    askedForMoney: true,
  },
];

// Digits of other scripts typed on a phone keyboard (Arabic-Indic, Persian, full width) read as 0–9.
const OTHER_DIGITS: readonly [number, number][] = [
  [0x0660, 0x0669],
  [0x06f0, 0x06f9],
  [0xff10, 0xff19],
];

/**
 * A whole number typed in a field, between 0 and max: "1800", "1 800 €", "1.800", "1,800.50", "١٨٠٠", "24 mois".
 * Only digits count (other text, spaces and currency signs are left out); dots and commas are thousands separators,
 * except one or two digits after the last one (cents), which are dropped. No digit → 0.
 */
export function parseWholeNumber(text: string, max: number): number {
  let s = "";
  for (const ch of text) {
    const code = ch.codePointAt(0) ?? 0;
    const range = OTHER_DIGITS.find(([from, to]) => code >= from && code <= to);
    // Arabic decimal and thousands separators (٫ ٬) read as "." and ",".
    const c = range
      ? String(code - range[0])
      : ch === "\u066b"
        ? "."
        : ch === "\u066c"
          ? ","
          : ch;
    if (/[0-9.,]/.test(c)) s += c;
  }
  const digits = s.replace(/[.,]\d{1,2}$/, "").replace(/[.,]/g, "");
  return digits === "" ? 0 : clamp(Number(digits), 0, max);
}

/** Euros a month in CFA francs at the fixed parity, rounded to 1,000 F (as "My estimated value"). */
export function eurToXof(eur: number): number {
  return Math.round((eur * EUR_TO_XOF) / 1000) * 1000;
}
