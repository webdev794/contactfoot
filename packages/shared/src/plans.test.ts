// Run: node --test packages/shared/src/plans.test.ts   (Node 23.6+ runs TypeScript directly)
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import {
  GIFT_MONTHS,
  GIFT_PLAN,
  giftPrice,
  MONTHLY_PRICES,
  MONTHS_PAID_PER_YEAR,
  PLAN_CARDS,
  planForRole,
  planPrice,
} from "./plans.ts";

const json = (path: string) =>
  JSON.parse(readFileSync(new URL(path, import.meta.url), "utf8"));

const LOCALES = ["fr", "en", "es", "pt", "de", "ru", "zh", "ar"];

test("monthly prices are the prototype's, in CFA francs and euros", () => {
  assert.deepEqual(planPrice("player_pro", "monthly"), { xof: 4900, eur: 7.5 });
  assert.deepEqual(planPrice("coach_pro", "monthly"), { xof: 7900, eur: 12 });
  assert.deepEqual(planPrice("club_agent", "monthly"), {
    xof: 49000,
    eur: 75,
  });
  assert.deepEqual(planPrice("photographer_pro", "monthly"), {
    xof: 9900,
    eur: 15.1,
  });
});

test("a year costs ten months (2 months free), euros to the cent", () => {
  assert.equal(MONTHS_PAID_PER_YEAR, 10);
  assert.deepEqual(planPrice("player_pro", "yearly"), { xof: 49000, eur: 75 });
  assert.deepEqual(planPrice("coach_pro", "yearly"), { xof: 79000, eur: 120 });
  assert.deepEqual(planPrice("club_agent", "yearly"), {
    xof: 490000,
    eur: 750,
  });
  assert.deepEqual(planPrice("photographer_pro", "yearly"), {
    xof: 99000,
    eur: 151,
  });
});

test("the free plan, unknown plans and unknown periods have no price", () => {
  assert.equal(planPrice("free", "monthly"), null);
  assert.equal(planPrice("free", "yearly"), null);
  assert.equal(planPrice("gold", "monthly"), null);
  assert.equal(planPrice("toString", "monthly"), null);
  assert.equal(planPrice("__proto__", "yearly"), null);
  assert.equal(planPrice("player_pro", "weekly"), null);
  // The table itself is never changed by a caller.
  const price = planPrice("player_pro", "monthly")!;
  price.xof = 1;
  assert.equal(MONTHLY_PRICES.player_pro.xof, 4900);
});

test("gift lengths and prices are the prototype's popup: 14,700 F, 29,400 F, 49,000 F", () => {
  assert.equal(GIFT_PLAN, "player_pro");
  assert.deepEqual(GIFT_MONTHS, [3, 6, 12]);
  assert.deepEqual(giftPrice(3), { xof: 14700, eur: 22.5 });
  assert.deepEqual(giftPrice(6), { xof: 29400, eur: 45 });
  // Twelve months is a year: the yearly price.
  assert.deepEqual(giftPrice(12), planPrice("player_pro", "yearly"));
  for (const months of [0, 1, 2, 4, 11, 13, 24, -3, 3.5, Number.NaN]) {
    assert.equal(giftPrice(months), null, String(months));
  }
});

test("five plans in the design's order, Player Pro highlighted", () => {
  assert.deepEqual(
    PLAN_CARDS.map((c) => c.code),
    json("./codes/plans.json"),
  );
  assert.deepEqual(
    PLAN_CARDS.filter((c) => c.popular).map((c) => c.code),
    ["player_pro"],
  );
  assert.deepEqual(
    PLAN_CARDS.map((c) => c.features.length),
    [3, 7, 4, 6, 4],
  );
  // Every paid plan has a price, the free one none.
  for (const card of PLAN_CARDS) {
    assert.equal(
      planPrice(card.code, "monthly") === null,
      card.code === "free",
      card.code,
    );
  }
  assert.deepEqual(json("./codes/plan_periods.json"), ["monthly", "yearly"]);
});

test("AI features and features not built yet carry the 'Coming soon' tag (Q15)", () => {
  const later = PLAN_CARDS.flatMap((c) =>
    c.features.filter((f) => f.later).map((f) => f.key),
  );
  assert.deepEqual(later, [
    "every_offer",
    "ai_match",
    "ai_video",
    "player_card",
    "featured",
    "coach_cv",
    "alerts",
    "portfolio",
    "photographer_badge",
  ]);
  // No AI feature is ever shown as available.
  for (const card of PLAN_CARDS) {
    for (const f of card.features) {
      if (f.key.startsWith("ai_")) assert.equal(f.later, true, f.key);
    }
  }
  // The verified club badge exists today (clubs are checked by Contactfoot).
  const club = PLAN_CARDS.find((c) => c.code === "club_agent")!;
  assert.ok(club.features.every((f) => !f.later));
});

test("B221: Club / Agent marks what only verified clubs and academies use (not agents or scouts)", () => {
  const marked = PLAN_CARDS.flatMap((c) =>
    c.features.filter((f) => f.verifiedClubs).map((f) => `${c.code}.${f.key}`),
  );
  // Offers, the talent search, shortlists and invitations, trial days, the verified badge (Q18, trial days, /agents).
  assert.deepEqual(marked, [
    "club_agent.post_offers",
    "club_agent.player_search",
    "club_agent.shortlist",
    "club_agent.trial_days",
    "club_agent.verified_badge",
  ]);
  // Messaging is for agents and scouts too (Messages rules); a marked feature exists today (no "Coming soon").
  const club = PLAN_CARDS.find((c) => c.code === "club_agent")!;
  assert.equal(
    club.features.find((f) => f.key === "messaging")?.verifiedClubs,
    undefined,
  );
  assert.ok(
    club.features.filter((f) => f.verifiedClubs).every((f) => !f.later),
  );
  for (const locale of LOCALES) {
    const note = json(`./i18n/locales/${locale}.json`)[
      "pricing.verified_clubs_note"
    ];
    assert.ok(typeof note === "string" && note.trim() !== "", locale);
  }
});

test("every plan name and feature has a text in the 8 languages", () => {
  const keys = new Set<string>(["pricing.name.free", "coming_soon.badge"]);
  for (const card of PLAN_CARDS) {
    keys.add(`plans.${card.code}`);
    keys.add(`pricing.cta.${card.code}`);
    for (const f of card.features) keys.add(`pricing.feature.${f.key}`);
  }
  for (const locale of LOCALES) {
    const texts = json(`./i18n/locales/${locale}.json`);
    for (const key of keys) {
      assert.ok(
        typeof texts[key] === "string" && texts[key].trim() !== "",
        `${locale}: ${key}`,
      );
    }
  }
});

test("each account type asks for its own plan; sponsors, admins and guests for none", () => {
  const roles: string[] = json("./codes/roles.json");
  const expected: Record<string, string | null> = {
    player: "player_pro",
    coach: "coach_pro",
    club: "club_agent",
    academy: "club_agent",
    agent: "club_agent",
    scout: "club_agent",
    photographer: "photographer_pro",
    sponsor: null,
    admin: null,
  };
  assert.deepEqual([...roles].sort(), Object.keys(expected).sort());
  for (const role of roles)
    assert.equal(planForRole(role), expected[role], role);
  assert.equal(planForRole(null), null);
  assert.equal(planForRole(undefined), null);
  assert.equal(planForRole("toString"), null);
});
