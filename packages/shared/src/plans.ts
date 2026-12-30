// Plans (plans.png, gift popup giftplayerproplans_popup.png): the five plans of the design, their indicative prices and
// their features, in one place: the page (backend/resources/js/pages/plans) only shows them, and the phone app can
// reuse them. There is no payment on Contactfoot for now: "Choose" stores a request (backend App\Models\PlanRequest),
// "Gift Player Pro" a gift request (App\Models\PlanGift). No price, amount or payment detail is ever sent or stored.
//
// Prices are the prototype's placeholders (its `plans` list: monthly CFA francs `m` and euros `eur`; a year is ten
// months, "Yearly (2 months free)"; the lengths and prices of its gift popup), to change when the client confirms
// them. The euro prices are the prototype's own figures, not a conversion at 655.957.
//
// Self-contained (no imports) so `node --test` can run plans.test.ts directly.

/** codes/plans.json */
export type PlanCode =
  | "free"
  | "player_pro"
  | "coach_pro"
  | "club_agent"
  | "photographer_pro";

/** codes/plan_periods.json */
export type PlanPeriodCode = "monthly" | "yearly";

export type PaidPlan = Exclude<PlanCode, "free">;

/** A price in CFA francs (whole francs) and in euros. */
export interface PlanPrice {
  xof: number;
  eur: number;
}

/** Monthly price of each paid plan (prototype placeholders). */
export const MONTHLY_PRICES: Readonly<Record<PaidPlan, PlanPrice>> = {
  player_pro: { xof: 4900, eur: 7.5 },
  coach_pro: { xof: 7900, eur: 12 },
  club_agent: { xof: 49000, eur: 75 },
  photographer_pro: { xof: 9900, eur: 15.1 },
};

/** A year costs ten months: "Yearly (2 months free)". */
export const MONTHS_PAID_PER_YEAR = 10;

const cents = (n: number): number => Math.round(n * 100) / 100;

const times = (price: PlanPrice, months: number): PlanPrice => ({
  xof: Math.round(price.xof * months),
  eur: cents(price.eur * months),
});

/** Price of a plan for a period; null for the free plan (and anything unknown). */
export function planPrice(plan: string, period: string): PlanPrice | null {
  const monthly = Object.prototype.hasOwnProperty.call(MONTHLY_PRICES, plan)
    ? MONTHLY_PRICES[plan as PaidPlan]
    : null;
  if (!monthly) return null;
  if (period === "yearly") return times(monthly, MONTHS_PAID_PER_YEAR);
  return period === "monthly" ? { ...monthly } : null;
}

/** The plan a gift is for: Player Pro only (the design's "Gift Player Pro"). */
export const GIFT_PLAN: PaidPlan = "player_pro";

/** Lengths offered in the gift popup, in months (the design: 3 to 12 months). */
export const GIFT_MONTHS: readonly number[] = [3, 6, 12];

/**
 * Price of a Player Pro gift: 3 and 6 months at the monthly price, 12 months at the yearly price (the prototype's
 * 14,700 F, 29,400 F and 49,000 F). Null for any other length.
 */
export function giftPrice(months: number): PlanPrice | null {
  if (!GIFT_MONTHS.includes(months)) return null;
  const monthly = MONTHLY_PRICES[GIFT_PLAN];
  return months === 12
    ? times(monthly, MONTHS_PAID_PER_YEAR)
    : times(monthly, months);
}

/**
 * A feature line of a plan card: its text is the translation key `pricing.feature.<key>`; `later` marks a feature
 * that is not on Contactfoot yet (shown with the "Coming soon" tag: AI features wait for the client's AI decision,
 * Q15; the others are not built yet).
 */
export interface PlanFeature {
  key: string;
  later: boolean;
  /**
   * Under the site's rules only members of a verified club or academy use it (posting offers and trial days, the
   * talent search, shortlists and invitations, the verified badge), never agents or scouts, who may still ask for
   * Club / Agent: the card says so in one note, `pricing.verified_clubs_note` (B221).
   */
  verifiedClubs?: boolean;
}

export interface PlanCard {
  code: PlanCode;
  features: readonly PlanFeature[];
  /** The design's highlighted plan (tag "Most popular", yellow button). */
  popular: boolean;
}

const now = (key: string): PlanFeature => ({ key, later: false });
const later = (key: string): PlanFeature => ({ key, later: true });
const verifiedClub = (key: string): PlanFeature => ({
  key,
  later: false,
  verifiedClubs: true,
});

/** The plans in the design's order, with the prototype's features. */
export const PLAN_CARDS: readonly PlanCard[] = [
  {
    code: "free",
    popular: false,
    features: [now("profile"), now("offers_per_week"), now("news")],
  },
  {
    code: "player_pro",
    popular: true,
    features: [
      later("every_offer"), // real-time alerts of new offers are not built yet
      later("ai_match"), // the site's match score is rule-based, not AI (Q15)
      now("unlimited_applications"),
      now("agents"),
      later("ai_video"), // Q15
      now("player_card"), // shareable player card: built 2026-12-28 (free for now, like everything)
      later("featured"),
    ],
  },
  {
    code: "coach_pro",
    popular: false,
    features: [
      now("coach_roles"),
      now("coach_cv"), // Coach CV and verified diplomas: built 2026-12-30 (free for now, like everything)
      now("club_contact"),
      later("alerts"),
    ],
  },
  {
    code: "club_agent",
    popular: false,
    features: [
      verifiedClub("post_offers"),
      verifiedClub("player_search"), // the talent search (Q18)
      now("messaging"), // agents and scouts too, under the Messages rules (B50)
      verifiedClub("shortlist"),
      verifiedClub("trial_days"),
      verifiedClub("verified_badge"), // clubs are verified by Contactfoot; agents never shown as "verified"
    ],
  },
  {
    code: "photographer_pro",
    popular: false,
    features: [
      now("profile_visible"),
      now("bookings"),
      later("portfolio"),
      later("photographer_badge"), // photographer profiles are declared, not checked yet
    ],
  },
];

/**
 * The plan an account type can ask for (the same rule as App\Models\PlanRequest::planFor): players Player Pro, coaches
 * Coach Pro, clubs, academies, agents and scouts Club / Agent, photographers Photographer Pro (asked for on the
 * Photographers page). Null for sponsors (sponsor packs on the Sponsors page), admins and guests.
 */
export function planForRole(role: string | null | undefined): PaidPlan | null {
  switch (role) {
    case "player":
      return "player_pro";
    case "coach":
      return "coach_pro";
    case "club":
    case "academy":
    case "agent":
    case "scout":
      return "club_agent";
    case "photographer":
      return "photographer_pro";
    default:
      return null;
  }
}
