// Run: node --test packages/shared/src/appWeb.b269.test.ts   (Node 23.6+ runs TypeScript directly)
// B269: offline, every page opened before reopens its saved copy (the address saved = the address reopened; the
// website's own requests don't replace the copy; no reload without network).
import assert from "node:assert/strict";
import { test } from "node:test";
import {
  choosePage,
  INERTIA_NO_CACHE_HEADER,
  logAddress,
  memberReload,
  nextOfflineView,
  ONLINE_VIEW,
  pageToSave,
  RESAVE_GAP_MS,
  resaveDue,
  sitePageUrl,
  type AppBadge,
  type OfflineView,
} from "./appWeb.ts";

const BASE = "https://testcaresortwork.co.in/ContactFoot";
const none = new Set<string>();
const SAVED: OfflineView = { source: "saved", failed: false };
const PANEL: OfflineView = { source: "saved", failed: true };
const member: AppBadge = {
  signedIn: true,
  bells: 0,
  messages: 0,
  role: "player",
};
const guest: AppBadge = { signedIn: false, bells: 0, messages: 0, role: null };

test("the page reopened offline from a tab button is the address saved in the background", () => {
  // The tab's button opens pageUrl(path, locale) = sitePageUrl; a page reached by the website's own navigation
  // (no lang, a trailing ?lang of another language, a #part) is saved at that same address.
  for (const [url, locale] of [
    [`${BASE}/passport`, "en"],
    [`${BASE}/passport?lang=fr`, "en"],
    [`${BASE}/coaches#top`, "ar"],
    [`${BASE}/coaches?LANG=pt`, "ar"],
  ] as const) {
    const path = url.slice(BASE.length).replace(/[?#].*$/, "");
    assert.equal(
      pageToSave(BASE, `${BASE}/agents?lang=${locale}`, url, locale, none),
      sitePageUrl(BASE, path, locale),
      url,
    );
  }
});

test("a page changed by the website's own request is saved again, also when it is the page loaded in full", () => {
  // My passport opened as a guest (its sign-in panel saved), then signed in on that panel: same address.
  const doc = `${BASE}/passport?lang=en`;
  assert.equal(pageToSave(BASE, doc, `${BASE}/passport`, "en", none), null);
  assert.equal(
    pageToSave(BASE, doc, `${BASE}/passport`, "en", none, true),
    doc,
  );
  assert.equal(pageToSave(BASE, doc, doc, "en", new Set([doc]), true), doc);
  // Still never: the Home, another site, addresses that are not pages.
  assert.equal(pageToSave(BASE, doc, `${BASE}/`, "en", none, true), null);
  assert.equal(
    pageToSave(BASE, doc, "https://example.com/passport", "en", none, true),
    null,
  );
  assert.equal(
    pageToSave(BASE, doc, `${BASE}/app/badge`, "en", none, true),
    null,
  );
  assert.equal(
    pageToSave(BASE, doc, `${BASE}/messages/unread`, "en", none, true),
    null,
  );
});

test("a page saved again after a request of the website waits RESAVE_GAP_MS before the next time", () => {
  assert.equal(resaveDue(undefined, 1000), true);
  assert.equal(resaveDue(1000, 1000 + RESAVE_GAP_MS - 1), false);
  assert.equal(resaveDue(1000, 1000 + RESAVE_GAP_MS), true);
  // The phone's clock set back: not blocked for ever.
  assert.equal(resaveDue(50_000, 1000), true);
});

test("the website's own requests skip the WebView's cache with a condition that is always met", () => {
  const [name, value] = INERTIA_NO_CACHE_HEADER;
  assert.equal(name, "If-Unmodified-Since");
  const date = Date.parse(value);
  assert.ok(
    Number.isFinite(date) && date > Date.parse("9999-01-01T00:00:00Z"),
    value,
  );
  assert.match(
    value,
    /^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/,
  );
  assert.equal(new Date(date).toUTCString(), value);
});

test("no /app/badge answer (offline) is no sign-out: no page reloads without network", () => {
  assert.deepEqual(memberReload(true, null, ONLINE_VIEW), {
    known: true,
    reload: false,
  });
  assert.deepEqual(memberReload(true, null, SAVED), {
    known: true,
    reload: false,
  });
  assert.deepEqual(memberReload(null, null, ONLINE_VIEW), {
    known: null,
    reload: false,
  });
  // The first answer only sets the state; the same answer changes nothing.
  assert.deepEqual(memberReload(null, member, ONLINE_VIEW), {
    known: true,
    reload: false,
  });
  assert.deepEqual(memberReload(true, member, ONLINE_VIEW), {
    known: true,
    reload: false,
  });
  // A real change reloads a page from the network…
  assert.deepEqual(memberReload(false, member, ONLINE_VIEW), {
    known: true,
    reload: true,
  });
  assert.deepEqual(memberReload(true, guest, ONLINE_VIEW), {
    known: false,
    reload: true,
  });
  // …but not a saved copy or the offline panel (they load again when the website answers: back-online).
  assert.deepEqual(memberReload(false, member, SAVED), {
    known: true,
    reload: false,
  });
  assert.deepEqual(memberReload(true, guest, PANEL), {
    known: false,
    reload: false,
  });
});

const android = { savedCopies: true };

test("online, a page chosen loads from the network; the page on screen chosen again reloads", () => {
  assert.deepEqual(choosePage(ONLINE_VIEW, { ...android, same: false, offline: false }), {
    view: ONLINE_VIEW,
    action: "load",
  });
  assert.deepEqual(choosePage(ONLINE_VIEW, { ...android, same: true, offline: false }), {
    view: ONLINE_VIEW,
    action: "reload",
  });
  // The website's 5xx / no answer while the phone is online: the panel goes, the page is asked again.
  assert.deepEqual(choosePage({ source: "network", failed: true }, { ...android, same: true, offline: false }), {
    view: ONLINE_VIEW,
    action: "reload",
  });
});

test("offline known, a page chosen opens straight from its saved copy, never first from the network (B269, 12-30)", () => {
  // The phone check of 2026-12-30: My space on My passport, Network on Licensed agents, airplane mode, then My career,
  // My passport, Coaches, Licensed agents chosen. Each one is loaded by the WebView on screen in cache mode at once.
  let mySpace: OfflineView = ONLINE_VIEW;
  let step = choosePage(mySpace, { ...android, same: false, offline: true }); // My career
  assert.deepEqual(step, { view: SAVED, action: "load" });
  mySpace = step.view;
  step = choosePage(mySpace, { ...android, same: true, offline: true }); // My career again
  assert.deepEqual(step, { view: SAVED, action: "reload" });
  step = choosePage(mySpace, { ...android, same: false, offline: true }); // My passport
  assert.deepEqual(step, { view: SAVED, action: "load" });

  const network = choosePage(ONLINE_VIEW, { ...android, same: false, offline: true }); // Coaches
  assert.deepEqual(network, { view: SAVED, action: "load" });
  assert.deepEqual(choosePage(network.view, { ...android, same: false, offline: true }), {
    view: SAVED,
    action: "load",
  }); // Licensed agents
});

test("offline known, the page on screen chosen again opens in a new WebView in cache mode", () => {
  // The WebView is still in normal cache mode: a reload or a new source with the same address would ask the network
  // (or load nothing), so a new WebView with the cache mode before its first load.
  assert.deepEqual(choosePage(ONLINE_VIEW, { ...android, same: true, offline: true }), {
    view: SAVED,
    action: "reopen",
  });
});

test("a saved copy or the panel chosen again reloads in the WebView already in cache mode", () => {
  assert.deepEqual(choosePage(SAVED, { ...android, same: true, offline: true }), { view: SAVED, action: "reload" });
  assert.deepEqual(choosePage(PANEL, { ...android, same: true, offline: true }), { view: SAVED, action: "reload" });
  // The app does not know yet that the website answers again: the saved copies stay until back-online.
  assert.deepEqual(choosePage(PANEL, { ...android, same: false, offline: false }), { view: SAVED, action: "load" });
});

test("no saved copies (iPhone): offline changes nothing, the page is asked from the network", () => {
  const iphone = { savedCopies: false };
  assert.deepEqual(choosePage(ONLINE_VIEW, { ...iphone, same: false, offline: true }), {
    view: ONLINE_VIEW,
    action: "load",
  });
  assert.deepEqual(choosePage({ source: "network", failed: true }, { ...iphone, same: true, offline: true }), {
    view: ONLINE_VIEW,
    action: "reload",
  });
});

test("the diagnostics log shows no personal data: page name, lang and parameter names only", () => {
  assert.equal(logAddress(BASE, `${BASE}/career?lang=en`), "/career?lang=en");
  assert.equal(logAddress(BASE, `${BASE}/coaches?country=ML&q=Moussa%20Diarra&lang=fr#top`), "/coaches?country&q&lang=fr");
  assert.equal(logAddress(BASE, `${BASE}/messages/42?lang=ar`), "/messages/:x?lang=ar");
  assert.equal(logAddress(BASE, `${BASE}/cv/Ab12Cd34Ef56Gh78?lang=en`), "/cv/:x?lang=en");
  assert.equal(logAddress(BASE, `${BASE}/admin/accounts/7`), "/admin/:x/:x");
  assert.equal(logAddress(BASE, `${BASE}/Moussa`), "/:x");
  assert.equal(logAddress(BASE, `${BASE}?lang=<script>`), "/?lang=:x");
  assert.equal(logAddress(BASE, `${BASE}/passport?email=a@b.c&lang=en`), "/passport?email&lang=en");
  assert.equal(logAddress(BASE, "https://example.com/coaches?lang=en"), "(other)");
});

test("the tester's steps: Coaches, then My passport, offline after the badge fails", () => {
  // Network tab on Licensed agents, offline: Coaches fails from the network, opens from the saved copy…
  let view: OfflineView = ONLINE_VIEW;
  const first = nextOfflineView(view, "load-error", true);
  assert.deepEqual(first, { view: SAVED, reopen: true });
  view = first.view;
  // …then /app/badge fails (no answer): before B269 this read as signed out and reloaded the page (an error → panel).
  assert.equal(memberReload(true, null, view).reload, false);
  assert.deepEqual(nextOfflineView(view, "loaded", true), {
    view: SAVED,
    reopen: false,
  });
});
