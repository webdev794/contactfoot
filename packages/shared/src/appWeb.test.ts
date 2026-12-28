// Run: node --test packages/shared/src/appWeb.test.ts   (Node 23.6+ runs TypeScript directly)
import assert from "node:assert/strict";
import { test } from "node:test";
import {
  APP_USER_AGENT_MARKER,
  badgeText,
  bestPagePath,
  isSiteHome,
  linkAction,
  memberDataStep,
  nextOfflineView,
  ONLINE_VIEW,
  parseBadge,
  showsSavedCopyBar,
  sitePageUrl,
  sitePath,
  splitUrl,
  webCacheMode,
  withLang,
} from "./appWeb.ts";

const SITE = "https://testcaresortwork.co.in/ContactFoot";

test("the User-Agent marker is the website's contract", () => {
  assert.equal(APP_USER_AGENT_MARKER, "ContactfootApp/1");
});

test("splitUrl keeps the path, query and #part; refuses other schemes", () => {
  assert.deepEqual(splitUrl("HTTPS://Example.COM/A/b?x=1#top"), {
    origin: "https://example.com",
    path: "/A/b",
    query: "?x=1",
    hash: "#top",
  });
  assert.equal(splitUrl("https://example.com")?.path, "/");
  assert.equal(splitUrl("mailto:a@b.c"), null);
  assert.equal(splitUrl("/news"), null);
  assert.equal(splitUrl("blob:https://example.com/1"), null);
});

test("pages open in the app's language", () => {
  assert.equal(sitePageUrl(SITE, "/news", "fr"), `${SITE}/news?lang=fr`);
  assert.equal(sitePageUrl(`${SITE}/`, "news", "ar"), `${SITE}/news?lang=ar`);
  assert.equal(sitePageUrl(SITE, "/", "en"), `${SITE}/?lang=en`);
  assert.equal(sitePageUrl("http://127.0.0.1:8510", "/login", "zh"), "http://127.0.0.1:8510/login?lang=zh");
  // An existing lang is replaced, other parameters and the #part kept.
  assert.equal(withLang(`${SITE}/news?lang=fr&tab=africa#scores`, "de"), `${SITE}/news?tab=africa&lang=de#scores`);
  assert.equal(withLang(`${SITE}/news?LANG=fr`, "ru"), `${SITE}/news?lang=ru`);
  assert.equal(withLang(`${SITE}/news?language=x`, "pt"), `${SITE}/news?language=x&lang=pt`);
  assert.equal(withLang("mailto:a@b.c", "fr"), "mailto:a@b.c");
});

test("sitePath: only the website's own folder counts as the website", () => {
  assert.equal(sitePath(SITE, `${SITE}/news/12?lang=fr`), "/news/12");
  assert.equal(sitePath(SITE, SITE), "/");
  assert.equal(sitePath(SITE, `${SITE}/`), "/");
  assert.equal(sitePath(SITE, `${SITE}?lang=fr`), "/");
  assert.equal(sitePath(SITE, "https://TESTCARESORTWORK.co.in/ContactFoot/plans"), "/plans");
  assert.equal(sitePath(SITE, "https://testcaresortwork.co.in/ContactFootX/plans"), null);
  assert.equal(sitePath(SITE, "https://testcaresortwork.co.in/other"), null);
  assert.equal(sitePath(SITE, "http://testcaresortwork.co.in/ContactFoot/plans"), null);
  assert.equal(sitePath(SITE, "https://evil.example/ContactFoot/plans"), null);
  assert.equal(sitePath(SITE, "https://testcaresortwork.co.in.evil.example/ContactFoot"), null);
  // A site at the domain root.
  assert.equal(sitePath("http://127.0.0.1:8510/", "http://127.0.0.1:8510/messages"), "/messages");
  assert.equal(sitePath("http://127.0.0.1:8510", "http://127.0.0.1:8511/messages"), null);
  assert.equal(isSiteHome(SITE, `${SITE}/?lang=ar`), true);
  assert.equal(isSiteHome(SITE, `${SITE}/news`), false);
});

test("linkAction: website pages stay in the app, other sites go to the browser", () => {
  assert.equal(linkAction(SITE, `${SITE}/opportunities`), "site");
  assert.equal(linkAction(SITE, "https://www.fifa.com/"), "browser");
  assert.equal(linkAction(SITE, "http://example.com"), "browser");
  assert.equal(linkAction(SITE, "https://testcaresortwork.co.in/other"), "browser");
  assert.equal(linkAction(SITE, "mailto:contact@contactfoot.app"), "system");
  assert.equal(linkAction(SITE, "tel:+22507000000"), "system");
  assert.equal(linkAction(SITE, "https://wa.me/225070000"), "browser");
  assert.equal(linkAction(SITE, "about:blank"), "inside");
  assert.equal(linkAction(SITE, "blob:https://testcaresortwork.co.in/abc"), "inside");
  assert.equal(linkAction(SITE, "data:text/plain,hi"), "inside");
});

test("bestPagePath marks the page the address belongs to", () => {
  const pages = ["/passport", "/career", "/messages", "/my-offers"];
  assert.equal(bestPagePath("/messages", pages), "/messages");
  assert.equal(bestPagePath("/messages/4", pages), "/messages");
  assert.equal(bestPagePath("/messagesX", pages), null);
  assert.equal(bestPagePath("/", pages), null);
  assert.equal(bestPagePath("/", ["/", "/news"]), "/");
  assert.equal(bestPagePath("/news", ["/", "/news"]), "/news");
});

test("parseBadge reads /app/badge; anything else is no badge", () => {
  assert.deepEqual(parseBadge({ signed_in: true, bells: 3, messages: 120 }), {
    signedIn: true,
    bells: 3,
    messages: 120,
    role: null,
  });
  assert.deepEqual(parseBadge({ signed_in: true, bells: 1, messages: 0, role: "club" })?.role, "club");
  assert.equal(parseBadge({ signed_in: true, bells: 0, messages: 0, role: "<b>" })?.role, null);
  // Signed out: never a count, even if one is sent.
  assert.deepEqual(parseBadge({ signed_in: false, bells: 4, messages: 2, role: "admin" }), {
    signedIn: false,
    bells: 0,
    messages: 0,
    role: null,
  });
  // Bad counts become 0.
  assert.deepEqual(parseBadge({ signed_in: true, bells: -2, messages: "5" }), {
    signedIn: true,
    bells: 0,
    messages: 0,
    role: null,
  });
  assert.equal(parseBadge({ signed_in: true, bells: 2.7, messages: Number.NaN })?.bells, 2);
  for (const bad of [null, undefined, "", "<html>404</html>", [], {}, { signed_in: "yes" }, { message: "Not Found" }]) {
    assert.equal(parseBadge(bad), null);
  }
});

test("badgeText: nothing for 0, then up to 99+", () => {
  assert.equal(badgeText(0), "");
  assert.equal(badgeText(-1), "");
  assert.equal(badgeText(Number.NaN), "");
  assert.equal(badgeText(1), "1");
  assert.equal(badgeText(99), "99");
  assert.equal(badgeText(100), "99+");
});

test("saved copies are read only while offline", () => {
  assert.equal(webCacheMode("network"), "LOAD_DEFAULT");
  assert.equal(webCacheMode("saved"), "LOAD_CACHE_ELSE_NETWORK");
});

test("a page that fails to load shows its saved copy (Android), then the offline panel", () => {
  // Android: the first failure opens the saved copy.
  let step = nextOfflineView(ONLINE_VIEW, "load-error", true);
  assert.deepEqual(step, { view: { source: "saved", failed: false }, reopen: true });
  // The saved copy is shown: the thin bar.
  step = nextOfflineView(step.view, "loaded", true);
  assert.deepEqual(step, { view: { source: "saved", failed: false }, reopen: false });
  assert.equal(showsSavedCopyBar(step.view), true);
  // Another page with no saved copy: the offline panel, no new attempt (no loop).
  step = nextOfflineView(step.view, "load-error", true);
  assert.deepEqual(step, { view: { source: "saved", failed: true }, reopen: false });
  assert.equal(showsSavedCopyBar(step.view), false);
  // A page with a saved copy chosen next: shown again.
  step = nextOfflineView(step.view, "loaded", true);
  assert.deepEqual(step.view, { source: "saved", failed: false });
  // iPhone / browser: no saved copies, the offline panel at once.
  assert.deepEqual(nextOfflineView(ONLINE_VIEW, "load-error", false), {
    view: { source: "network", failed: true },
    reopen: false,
  });
});

test("Try again and the network coming back load pages normally again", () => {
  const saved = { source: "saved" as const, failed: false };
  assert.deepEqual(nextOfflineView(saved, "retry", true), { view: ONLINE_VIEW, reopen: true });
  assert.deepEqual(nextOfflineView({ source: "saved", failed: true }, "back-online", true), {
    view: ONLINE_VIEW,
    reopen: true,
  });
  assert.deepEqual(nextOfflineView(saved, "back-online", true), { view: ONLINE_VIEW, reopen: true });
  assert.deepEqual(nextOfflineView({ source: "network", failed: true }, "back-online", false), {
    view: ONLINE_VIEW,
    reopen: true,
  });
  // Online and showing a page: nothing changes.
  assert.deepEqual(nextOfflineView(ONLINE_VIEW, "back-online", true), { view: ONLINE_VIEW, reopen: false });
  assert.deepEqual(nextOfflineView(ONLINE_VIEW, "loaded", true), { view: ONLINE_VIEW, reopen: false });
  assert.equal(showsSavedCopyBar(ONLINE_VIEW), false);
});

test("saved pages and cookies are cleared when the member is no longer signed in", () => {
  const member = { signedIn: true, bells: 0, messages: 0, role: null };
  const guest = { signedIn: false, bells: 0, messages: 0, role: null };
  assert.equal(memberDataStep(false, member), "remember");
  assert.equal(memberDataStep(true, member), "none");
  // Signed out, account deleted or session ended (also after a restart: the phone remembers).
  assert.equal(memberDataStep(true, guest), "clear");
  assert.equal(memberDataStep(false, guest), "none");
  // No answer (offline, no /app/badge): never clear on a guess.
  assert.equal(memberDataStep(true, null), "none");
  assert.equal(memberDataStep(false, null), "none");
});
