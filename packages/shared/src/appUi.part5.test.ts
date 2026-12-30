// Run: node --test packages/shared/src/appUi.part5.test.ts   (phone app part 5: Share, links opened in the app,
// pages reached through links saved for offline)
import assert from "node:assert/strict";
import { test } from "node:test";
import {
  canSharePath,
  linkPlace,
  SHARE_HIDDEN_PAGE_PATHS,
  SHARE_PAGE_PATHS,
  SHARE_TITLE_MAX,
  shareMessage,
  shareTitle,
} from "./appUi.ts";
import appConfig, { linkFilterData } from "../../../mobile/app.config.ts";
import {
  MAX_SAVED_IN_BACKGROUND,
  pageToSave,
  publicPageUrl,
  safeSitePath,
  siteRelative,
} from "./appWeb.ts";
import { MENU, PAGES } from "./nav.ts";

const BASE = "https://testcaresortwork.co.in/ContactFoot";
const ROOT = "https://contactfoot.example";

const groupPaths = (id: string) => {
  const entry = MENU.find((e) => e.type === "group" && e.id === id);
  if (!entry || entry.type !== "group") return [];
  return entry.pages.map((p) => PAGES.find((page) => page.id === p)!.path);
};
const GROUPS = {
  my_space: groupPaths("my_space"),
  network: groupPaths("network"),
};

test("every website menu page is decided: Share shown or hidden, never both", () => {
  for (const page of PAGES) {
    const shown = SHARE_PAGE_PATHS.includes(page.path);
    const hidden = SHARE_HIDDEN_PAGE_PATHS.includes(page.path);
    assert.ok(shown !== hidden, `${page.path} must be in exactly one list`);
    assert.equal(canSharePath(page.path), shown, page.path);
  }
});

test("Share: public pages and the pages under them; the member's own pages, account pages and unknown paths: no", () => {
  for (const path of [
    "/",
    "/opportunities",
    "/trial-days",
    "/news",
    "/news/12",
    "/community",
    "/plans",
    "/protect",
    "/privacy",
    "/account-deletion",
    // B266: the public player card.
    "/card/AbCdEf0123456789AbCdEf0123456789",
    // The public Coach CV.
    "/cv/AbCdEf0123456789AbCdEf0123456789",
  ])
    assert.equal(canSharePath(path), true, path);
  for (const path of [
    "/passport",
    "/career",
    "/video-studio",
    "/virtual-trials",
    "/messages",
    "/messages/4",
    "/my-offers",
    "/admin",
    "/admin/accounts",
    "/value",
    "/login",
    "/register",
    "/forgot-password",
    "/reset-password/abc",
    "/verify-email",
    "/settings/profile",
    "/notifications",
    "/app/notifications",
    "/guardian/invitations/1/email/tok",
    "/opportunitiesX",
    "/newsletter",
    "/unknown",
    "/cardX/abc",
    "/cvX/abc",
    "",
    null,
    undefined,
  ])
    assert.equal(canSharePath(path), false, String(path));
});

test("the shared address is the website's public one, without the app's lang", () => {
  assert.equal(
    siteRelative(BASE, `${BASE}/opportunities?offer=12&lang=fr`),
    "/opportunities?offer=12",
  );
  assert.equal(
    siteRelative(BASE, `${BASE}/trial-days?lang=ar&day=3#top`),
    "/trial-days?day=3#top",
  );
  assert.equal(siteRelative(BASE, `${BASE}?lang=fr`), "/");
  assert.equal(siteRelative(BASE, `${BASE}/news/12?LANG=pt`), "/news/12");
  assert.equal(
    siteRelative(BASE, `${BASE}/news?language=fr`),
    "/news?language=fr",
  );
  assert.equal(
    siteRelative(BASE, "https://other.example/ContactFoot/news"),
    null,
  );
  assert.equal(
    siteRelative(BASE, "https://testcaresortwork.co.in/ContactFootX/news"),
    null,
  );
  assert.equal(
    siteRelative(BASE, "https://testcaresortwork.co.in/other"),
    null,
  );
  assert.equal(
    siteRelative(BASE, "http://testcaresortwork.co.in/ContactFoot/news"),
    null,
  );
  assert.equal(siteRelative(ROOT, `${ROOT}/plans?lang=de`), "/plans");
  assert.equal(
    publicPageUrl(BASE, "/opportunities?offer=12"),
    `${BASE}/opportunities?offer=12`,
  );
  assert.equal(publicPageUrl(`${BASE}/`, "/"), `${BASE}/`);
  assert.equal(publicPageUrl(ROOT, "/"), `${ROOT}/`);
});

test("the shared message: one clean title line, then the address", () => {
  assert.equal(
    shareMessage("Trial days - Contactfoot", `${BASE}/trial-days`),
    `Trial days - Contactfoot\n${BASE}/trial-days`,
  );
  assert.equal(shareTitle(""), "Contactfoot");
  assert.equal(shareTitle(null), "Contactfoot");
  assert.equal(shareTitle(" \u202e\u2066 "), "Contactfoot");
  assert.equal(shareTitle("Offres\n\t- Contactfoot"), "Offres - Contactfoot");
  assert.equal(
    shareTitle("\u202eabc\u202c - Contactfoot"),
    "abc - Contactfoot",
  );
  assert.equal(shareTitle("الفرص - Contactfoot"), "الفرص - Contactfoot");
  const long = shareTitle("x".repeat(500));
  assert.equal(Array.from(long).length, SHARE_TITLE_MAX);
  assert.ok(long.endsWith("…"));
  assert.equal(
    Array.from(shareTitle("😀".repeat(200))).length,
    SHARE_TITLE_MAX,
  );
  assert.equal(
    shareTitle("y".repeat(SHARE_TITLE_MAX)),
    "y".repeat(SHARE_TITLE_MAX),
  );
});

test("a link opens in the right tab, or above the tabs", () => {
  assert.equal(linkPlace("/", GROUPS), "home");
  assert.equal(linkPlace("/opportunities", GROUPS), "opportunities");
  assert.equal(linkPlace("/opportunities/12", GROUPS), "opportunities");
  for (const path of [
    "/passport",
    "/messages/4",
    "/my-offers",
    "/admin/accounts",
    "/protect",
    "/scholarships",
  ])
    assert.equal(linkPlace(path, GROUPS), "my_space", path);
  for (const path of [
    "/agents",
    "/coaches",
    "/clubs",
    "/community",
    "/sponsors",
    "/photographers",
  ])
    assert.equal(linkPlace(path, GROUPS), "network", path);
  for (const path of [
    "/news/12",
    "/trial-days",
    "/value",
    "/plans",
    "/login",
    "/settings/profile",
    "/app/notifications",
    "/privacy",
    "/unknown",
    "/opportunitiesX",
    "/passports",
  ])
    assert.equal(linkPlace(path, GROUPS), "above", path);
});

test("a website address in a route parameter: one leading slash, no spaces or control characters", () => {
  assert.equal(safeSitePath("/news/12?x=1#a"), "/news/12?x=1#a");
  assert.equal(safeSitePath("/"), "/");
  for (const bad of [
    "//evil.example/x",
    "https://evil.example",
    "news",
    "",
    "/a b",
    "/a\\b",
    "/a\u0000b",
    "/a\u007fb",
    "/a\nb",
    `/${"a".repeat(2000)}`,
    null,
    undefined,
    12,
    ["/news"],
  ])
    assert.equal(safeSitePath(bad), null, JSON.stringify(bad));
});

test("a page reached through a link is loaded once in the background, in the app's language", () => {
  const doc = `${BASE}/opportunities?lang=fr`;
  const none = new Set<string>();
  assert.equal(
    pageToSave(BASE, doc, `${BASE}/trial-days`, "fr", none),
    `${BASE}/trial-days?lang=fr`,
  );
  assert.equal(
    pageToSave(BASE, doc, `${BASE}/opportunities?offer=12#apply`, "fr", none),
    `${BASE}/opportunities?offer=12&lang=fr`,
  );
  // The page loaded in full is saved already (also after a #part or a lang only change).
  assert.equal(
    pageToSave(BASE, doc, `${BASE}/opportunities`, "fr", none),
    null,
  );
  assert.equal(
    pageToSave(BASE, doc, `${BASE}/opportunities#x`, "fr", none),
    null,
  );
  assert.equal(
    pageToSave(BASE, doc, `${BASE}/opportunities?lang=fr`, "fr", none),
    null,
  );
  // Once per address.
  assert.equal(
    pageToSave(
      BASE,
      doc,
      `${BASE}/trial-days`,
      "fr",
      new Set([`${BASE}/trial-days?lang=fr`]),
    ),
    null,
  );
  // Another language is another address.
  assert.equal(
    pageToSave(
      BASE,
      doc,
      `${BASE}/trial-days`,
      "ar",
      new Set([`${BASE}/trial-days?lang=fr`]),
    ),
    `${BASE}/trial-days?lang=ar`,
  );
  assert.ok(MAX_SAVED_IN_BACKGROUND >= 10);
});

test("never in the background: the Home, other sites, feeds, downloads and videos", () => {
  const doc = `${BASE}/opportunities?lang=en`;
  const none = new Set<string>();
  for (const url of [
    `${BASE}/`,
    `${BASE}?lang=en`,
    "https://other.example/ContactFoot/news",
    "https://testcaresortwork.co.in/ContactFootX/news",
    `${BASE}/app/badge`,
    `${BASE}/notifications`,
    `${BASE}/account/export`,
    `${BASE}/media/4/stream`,
    `${BASE}/logout`,
    `${BASE}/api/v1/home`,
    `${BASE}/messages/unread`,
    `${BASE}/protect/agents?q=x`,
    `${BASE}/storage/x.jpg`,
    "about:blank",
    "blob:https://x/y",
  ])
    assert.equal(pageToSave(BASE, doc, url, "en", none), null, url);
  // Pages next to those names are pages.
  assert.equal(
    pageToSave(BASE, doc, `${BASE}/app/notifications`, "en", none),
    `${BASE}/app/notifications?lang=en`,
  );
  assert.equal(
    pageToSave(BASE, doc, `${BASE}/messages/4`, "en", none),
    `${BASE}/messages/4?lang=en`,
  );
});

test("Android intent filter: https on the site's host, its folder and below only", () => {
  assert.deepEqual(linkFilterData(`${BASE}/`), [
    { scheme: "https", host: "testcaresortwork.co.in", path: "/ContactFoot" },
    {
      scheme: "https",
      host: "testcaresortwork.co.in",
      pathPrefix: "/ContactFoot/",
    },
  ]);
  assert.deepEqual(linkFilterData("https://Contactfoot.Example"), [
    { scheme: "https", host: "contactfoot.example", pathPrefix: "/" },
  ]);
  assert.deepEqual(linkFilterData("http://127.0.0.1:8510"), [
    { scheme: "http", host: "127.0.0.1", pathPrefix: "/" },
  ]);
  assert.deepEqual(linkFilterData("not a url"), []);
  assert.deepEqual(linkFilterData("ftp://x.example/a"), []);
});

test("the app config adds one intent filter for the build's site address, autoVerify off", () => {
  const before = process.env.EXPO_PUBLIC_API_URL;
  try {
    delete process.env.EXPO_PUBLIC_API_URL;
    const base = {
      name: "Contactfoot",
      slug: "contactfoot",
      android: { package: "com.contactfoot.app" },
    };
    const made = appConfig({ config: base } as never);
    assert.equal(made.android?.package, "com.contactfoot.app");
    assert.deepEqual(made.android?.intentFilters, [
      {
        action: "VIEW",
        autoVerify: false,
        data: linkFilterData(BASE),
        category: ["BROWSABLE", "DEFAULT"],
      },
    ]);
    process.env.EXPO_PUBLIC_API_URL = "https://contactfoot.example/";
    const root = appConfig({ config: base } as never);
    assert.deepEqual(root.android?.intentFilters?.[0]?.data, [
      { scheme: "https", host: "contactfoot.example", pathPrefix: "/" },
    ]);
  } finally {
    if (before === undefined) delete process.env.EXPO_PUBLIC_API_URL;
    else process.env.EXPO_PUBLIC_API_URL = before;
  }
});
