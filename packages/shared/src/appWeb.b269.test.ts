// Run: node --test packages/shared/src/appWeb.b269.test.ts   (Node 23.6+ runs TypeScript directly)
// B269: offline, every page opened before reopens its saved copy (the address saved = the address reopened; the
// website's own requests don't replace the copy; no reload without network).
import assert from "node:assert/strict";
import { test } from "node:test";
import {
  INERTIA_NO_CACHE_HEADER,
  memberReload,
  nextOfflineView,
  ONLINE_VIEW,
  pageToSave,
  RESAVE_GAP_MS,
  resaveDue,
  sameChoiceStep,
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

test("offline, the page chosen again opens from its saved copy instead of a reload", () => {
  assert.equal(sameChoiceStep(ONLINE_VIEW), "reload");
  assert.equal(sameChoiceStep({ source: "network", failed: true }), "reload");
  assert.equal(sameChoiceStep(SAVED), "reopen");
  assert.equal(sameChoiceStep(PANEL), "reopen");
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
