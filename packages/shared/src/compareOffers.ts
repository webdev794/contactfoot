// Data › Compare offers: a rule-based comparison of up to three job or trial offers a player received (the prototype's
// coEval), labelled "not AI" on the page (Q15). The one place for the score, the warnings and the strongest offer: the
// page (backend/resources/js/pages/compare-offers) only shows them. It runs in the browser only: what the player types
// is never sent to the server or stored (no endpoint, nothing to export or erase).
// Warnings are codes, translated in the apps: compare_offers.warnings.<code>.
// Self-contained (no imports) so `node --test` can run compareOffers.test.ts directly. The page runs the shared scam
// checker (offerChecker.ts checkMessage) on the club name and passes what it found in ComparedOffer.clubSigns.

/** At most three offers side by side (prototype). */
export const MAX_OFFERS = 3;

/** Longest length the page accepts, in months (prototype field limit). */
export const MAX_MONTHS = 72;

/** Highest net salary per month the page accepts, in euros (a typing limit, far above the salary cap of the score). */
export const MAX_SALARY_EUR = 1_000_000;

/** Fixed parity of the CFA franc (XOF, XAF) to the euro, as on "My estimated value". */
export const EUR_TO_XOF = 655.957;

/** The same typing limit when the salary is typed in CFA francs (B203). */
export const MAX_SALARY_XOF = Math.round(MAX_SALARY_EUR * EUR_TO_XOF);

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
 * under-18 (FIFA RSTP art. 18.2: three years at most with a new club). Not in the prototype: a salary over €20,000
 * a month asks to check the currency (B203: an amount in CFA francs typed as euros, or pay too good to be true).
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
  veryHighSalary: 20_000,
  veryLongMonths: 48,
  minorMaxMonths: 36,
} as const;

/** What the shared scam checker (offerChecker.ts checkMessage) found in the club's name. */
export interface ClubNameSigns {
  /** Checker flag codes (OfferCheckFlag: asks_for_money, guaranteed_visa…). */
  flags: readonly string[];
  /** A phone number, an email address, a link or a social media handle. */
  outsideContact: boolean;
}

/**
 * Checker signs in the club's name that make the offer red, like "I am asked for money" (B202): a money request or a
 * "guaranteed" visa or contract. Other signs (contact details, urgency, documents asked) stay amber.
 */
export const SERIOUS_CLUB_SIGNS: readonly string[] = [
  "asks_for_money",
  "guaranteed_visa",
  "guaranteed_contract",
];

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
  /** Signs the scam checker found in the club's name (left out or null: not checked). */
  clubSigns?: ClubNameSigns | null;
}

export type OfferWarningCode =
  | "asked_for_money"
  | "no_written_contract"
  | "minor_long_contract"
  | "minor_abroad"
  | "minor_home_unknown"
  | "club_signs"
  | "low_salary"
  | "very_high_salary"
  | "no_housing"
  | "very_long_contract"
  | "minor_no_country";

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
  /**
   * The offer counts in the comparison: it has a club name, a salary or a red warning (B200: a red warning always
   * shows, also on a column without a club or a salary). An offer that doesn't count shows no score and no warning.
   */
  counted: boolean;
}

export interface CompareContext {
  /** "I am under 18" is ticked: the FIFA rules on minors apply. */
  minor: boolean;
  /**
   * The player's own country (passport residence, else origin, else chosen on the page): under 18, an offer in another
   * country is a move abroad. Unknown (B201): every offer with a country is red until the country is chosen.
   */
  homeCountry?: string | null;
}

/** Which offer the page names as the strongest (prototype: the best score among offers without a red warning). */
export type Strongest =
  | { kind: "offer"; index: number; score: number }
  /** Every offer that counts has a red warning: "Don't sign anything yet." */
  | { kind: "all_red" }
  /** Nothing to compare yet (only empty offers). */
  | { kind: "none_filled" };

const clamp = (n: number, min: number, max: number) =>
  Number.isNaN(n) ? min : Math.min(max, Math.max(min, n));

/** League points of a code of value_league_levels; any other text counts 0 (also "constructor", "__proto__": B211). */
const leaguePoints = (level: string) =>
  Object.prototype.hasOwnProperty.call(LEAGUE_LEVEL_POINTS, level)
    ? LEAGUE_LEVEL_POINTS[level]
    : 0;

/** red for a money request or a "guaranteed" visa or contract in the club's name, amber for other signs (B202). */
function clubSignsLevel(
  signs: ClubNameSigns | null | undefined,
): OfferWarningLevel | null {
  if (!signs) return null;
  if (signs.flags.some((flag) => SERIOUS_CLUB_SIGNS.includes(flag)))
    return "red";
  return signs.flags.length > 0 || signs.outsideContact ? "amber" : null;
}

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
    leaguePoints(offer.level) +
    (offer.housing ? r.housingPoints : 0) +
    (offer.flights ? r.flightsPoints : 0) +
    (offer.writtenContract ? r.writtenContractPoints : 0) +
    (Math.min(months, r.lengthCap) / r.lengthCap) * r.lengthPoints;

  const warnings: OfferWarning[] = [];
  const red = (code: OfferWarningCode) => warnings.push({ code, level: "red" });
  const amber = (code: OfferWarningCode) =>
    warnings.push({ code, level: "amber" });
  const signs = clubSignsLevel(offer.clubSigns);

  // Asked to pay always wins: a real club never asks a player for money.
  if (offer.askedForMoney) {
    red("asked_for_money");
    score = 0;
  }
  if (!offer.writtenContract) red("no_written_contract");
  if (context.minor && months > r.minorMaxMonths) red("minor_long_contract");
  if (context.minor && offer.country) {
    // FIFA art. 19: a move abroad only in five exceptions. Own country unknown: it may be abroad (B201).
    if (!context.homeCountry) red("minor_home_unknown");
    else if (isAbroad(offer.country, context.homeCountry)) red("minor_abroad");
  }
  if (signs === "red") red("club_signs");
  if (salary > 0 && salary < r.lowSalary) amber("low_salary");
  if (salary > r.veryHighSalary) amber("very_high_salary");
  if (!offer.housing) amber("no_housing");
  // For an under-18 the red FIFA warning above already covers a long contract (prototype).
  if (!context.minor && months > r.veryLongMonths) amber("very_long_contract");
  if (context.minor && !offer.country) amber("minor_no_country");
  if (signs === "amber") amber("club_signs");

  const isRed = warnings.some((w) => w.level === "red");
  return {
    score: Math.round(score),
    warnings,
    red: isRed,
    counted: isRed || isFilled(offer),
  };
}

/** A club in another country than the player's own (both known). */
export function isAbroad(
  country: string,
  homeCountry: string | null | undefined,
): boolean {
  return !!country && !!homeCountry && country !== homeCountry;
}

// Invisible and direction-control characters: zero-width spaces and joiners, direction marks, embeddings, overrides and
// isolates, fillers. Left out of a club name before it is shown or counted (B210): a pasted name could otherwise
// reverse the rest of the "Strongest offer" line, or look filled while it shows nothing.
const INVISIBLE_IN_NAMES =
  /[\u00AD\u034F\u061C\u115F\u1160\u17B4\u17B5\u180B-\u180F\u200B-\u200F\u202A-\u202E\u2060-\u206F\u3164\uFEFF\uFFA0]/gu;

/** The club name as shown on the page: without invisible and direction-control characters. */
export function cleanClubName(club: string): string {
  return club.replace(INVISIBLE_IN_NAMES, "");
}

/** An offer is filled in once it has a club name or a salary: a new, empty column is never "the strongest". */
export function isFilled(offer: ComparedOffer): boolean {
  return cleanClubName(offer.club).trim() !== "" || offer.salary > 0;
}

/** Every offer's result and the strongest one (ties: the first). */
export function compareOffers(
  offers: readonly ComparedOffer[],
  context: CompareContext,
): { results: OfferResult[]; strongest: Strongest } {
  const results = offers.map((offer) => scoreOffer(offer, context));
  let best: { index: number; score: number } | null = null;
  let counted = 0;
  for (let index = 0; index < results.length; index++) {
    const { counted: counts, red, score } = results[index];
    if (!counts) continue;
    counted++;
    if (!red && (best === null || score > best.score)) best = { index, score };
  }
  const strongest: Strongest = best
    ? { kind: "offer", ...best }
    : counted > 0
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

// ---- Typed numbers ----------------------------------------------------------------------------------------------

// Digits of other scripts typed on a phone keyboard (Arabic-Indic, Persian, full width) read as 0–9.
const OTHER_DIGITS: readonly [number, number][] = [
  [0x0660, 0x0669],
  [0x06f0, 0x06f9],
  [0xff10, 0xff19],
];
// Decimal and thousands separators of other scripts: Arabic (٫ ٬، ), full width (． ，).
const OTHER_SEPARATORS: Readonly<Record<string, string>> = {
  "\u066b": ".",
  "\u066c": ",",
  "\u060c": ",",
  "\uff0e": ".",
  "\uff0c": ",",
};

/** The text with every digit as 0–9 and the separators of other scripts as "." and ",". */
function westernDigits(text: string): string {
  let s = "";
  for (const ch of text) {
    const code = ch.codePointAt(0) ?? 0;
    const range = OTHER_DIGITS.find(([from, to]) => code >= from && code <= to);
    s += range ? String(code - range[0]) : (OTHER_SEPARATORS[ch] ?? ch);
  }
  return s;
}

// The first number of a text: digits with "." or "," between them ("1.800", "1,800.50"), or groups of three digits
// after a space or an apostrophe ("1 800", "1'800"; "1800 12" stops at 1800).
const FIRST_NUMBER =
  /\d+(?:[.,]\d+|[ \u00a0\u2007\u2009\u202f'’]\d{3}(?!\d))*/u;
// A minus sign before the number, with nothing else before it but spaces and currency signs ("-1800", "€ -1800"): a
// negative amount or length is refused (0). "Salary - 1800" is not a minus.
const MINUS_BEFORE = /^[\s\p{Sc}]*[-\u2212]\s*$/u;

/** Words that multiply an amount ("1.5k", "300 mille", "2 millions"), in the 8 site languages. */
const AMOUNT_MULTIPLIERS: readonly [RegExp, number][] = [
  [
    /^(?:k|mille|mil|thousand|tausend|тыс\p{L}*|ألف|الف|آلاف|千)(?![\p{L}])/u,
    1_000,
  ],
  [/^万(?![\p{L}])/u, 10_000],
  [
    /^(?:m|mn|mio|million\p{L}*|mill[oó]n|millones|milh[aã]o|milh[oõ]es|млн|миллион\p{L}*|مليون|ملايين|百万)(?![\p{L}])/u,
    1_000_000,
  ],
];

/**
 * A whole amount typed in a field, between 0 and max (B204): the first number of the text ("1800", "1 800 €",
 * "1.800", "1,800.50", "١٨٠٠", "1800 € (12 mois)" → 1800). Dots and commas are thousands separators, except one or two
 * digits after the last one (cents, dropped). "k", "mille", "million"… after the number multiply it ("1.5k" → 1500),
 * "1e6" is a million. A minus before the number, or no digit at all → 0.
 */
export function parseAmount(text: string, max: number): number {
  const s = westernDigits(text);
  const found = FIRST_NUMBER.exec(s);
  if (!found || MINUS_BEFORE.test(s.slice(0, found.index))) return 0;
  const number = found[0];
  const after = s.slice(found.index + number.length);

  const exponent = /^[eE]\+?(\d{1,2})(?![\p{L}\p{N}])/u.exec(after);
  if (exponent && /^\d+(?:\.\d+)?$/.test(number))
    return Math.round(clamp(Number(`${number}e${exponent[1]}`), 0, max));

  const word = after.replace(/^\s+/u, "").toLowerCase();
  const multiplier = AMOUNT_MULTIPLIERS.find(([pattern]) =>
    pattern.test(word),
  )?.[1];
  if (multiplier) {
    // "1.5k", "1,5 million": one or two digits after the separator are decimals here.
    const decimal = /^(\d+)[.,](\d{1,2})$/.exec(number);
    const value = decimal
      ? Number(`${decimal[1]}.${decimal[2]}`)
      : Number(number.replace(/\D/g, ""));
    return Math.round(clamp(value * multiplier, 0, max));
  }
  const digits = number.replace(/[.,]\d{1,2}$/, "").replace(/\D/g, "");
  return clamp(Number(digits), 0, max);
}

/** Words for a year (and a football season) after a length, in the 8 site languages: the number counts 12 months. */
const YEAR_WORDS = new Set([
  ...["y", "yr", "yrs", "year", "years", "season", "seasons"],
  ...["an", "ans", "année", "années", "annee", "annees", "saison", "saisons"],
  ...["año", "años", "ano", "anos", "temporada", "temporadas"],
  ...["época", "épocas", "epoca", "epocas"],
  ...["j", "jahr", "jahre", "jahren", "saisonen"],
  ...["г", "год", "года", "годы", "годов", "лет", "сезон", "сезона", "сезонов"],
  ...["年", "赛季", "个赛季", "個賽季"],
  ...["سنة", "سنه", "سنوات", "سنين", "عام", "أعوام", "اعوام", "موسم", "مواسم"],
]);

/** Words for a month, in the 8 site languages ("2 years 6 months"). */
const MONTH_WORDS = new Set([
  ...["m", "mo", "mos", "month", "months", "mois"],
  ...["mes", "meses", "mês"],
  ...["monat", "monate", "monaten"],
  ...["мес", "месяц", "месяца", "месяцев"],
  ...["月", "个月", "個月"],
  ...["شهر", "شهور", "أشهر", "اشهر"],
]);
// Chinese writes the next word right after the unit ("3年合同", a 3-year contract): read the unit at the start.
const CJK_YEAR = /^(?:年|个?赛季|個?賽季)/u;
const CJK_MONTH = /^(?:个|個)?月/u;

const isYearWord = (word: string) =>
  YEAR_WORDS.has(word) || CJK_YEAR.test(word);
const isMonthWord = (word: string) =>
  MONTH_WORDS.has(word) || CJK_MONTH.test(word);

/**
 * A length typed in the "Length (months)" field, in months between 0 and MAX_MONTHS (B204): "24", "24 mois", "٢٤"
 * → 24; a number followed by a word for years or seasons counts 12 months each ("5 years", "5 ans", "3 años",
 * "2 Jahre", "3 года", "3年", "٣ سنوات", "3 saisons"; "1.5 years" → 18), plus the months after it ("2 ans 6 mois" →
 * 30). A minus before the number, or no digit at all → 0.
 */
export function parseMonths(text: string): number {
  const s = westernDigits(text).toLowerCase();
  const first = /(\d+(?:[.,]\d+)?)\s*-?\s*(\p{L}*)/u.exec(s);
  if (!first || MINUS_BEFORE.test(s.slice(0, first.index))) return 0;
  const n = Number(first[1].replace(",", "."));
  if (!isYearWord(first[2])) return clamp(Math.floor(n), 0, MAX_MONTHS);

  let months = n * 12;
  // "2 ans 6 mois": the months after the years (not "2 years (24 months)", which says the same thing twice).
  const rest = /(\d+)\s*(\p{L}*)/u.exec(s.slice(first.index + first[0].length));
  if (rest && isMonthWord(rest[2]) && Number(rest[1]) < 12)
    months += Number(rest[1]);
  return clamp(Math.round(months), 0, MAX_MONTHS);
}

/** Euros a month in CFA francs at the fixed parity, rounded to 1,000 F (as "My estimated value"). */
export function eurToXof(eur: number): number {
  return Math.round((eur * EUR_TO_XOF) / 1000) * 1000;
}

/** CFA francs in whole euros at the fixed parity (a salary typed in F CFA, B203). */
export function xofToEur(xof: number): number {
  return Math.round(xof / EUR_TO_XOF);
}
