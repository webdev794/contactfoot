// Run: node --test packages/shared/src/appUi.part4.test.ts   (phone app part 4: error texts, WebViews kept alive)
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import {
  EMPTY_POOL,
  isLive,
  isServerError,
  LOAD_PROBLEM_TEXT,
  loadProblem,
  MAX_LIVE_WEBVIEWS,
  poolBlur,
  poolFocus,
  poolRemove,
  poolTrim,
  SAVED_COPY_TEXT,
  type WebViewPool,
} from "./appUi.ts";

test("an answer from the website (404, 500…) is never 'check your connection'", () => {
  for (const network of [
    null,
    undefined,
    { isConnected: false, isInternetReachable: false },
    { isConnected: true, isInternetReachable: true },
  ])
    assert.equal(loadProblem(true, network), "unavailable");
});

test("no answer: the phone's network decides", () => {
  // Online (Wi-Fi or mobile data) but the site timed out or can't be reached.
  assert.equal(
    loadProblem(false, { isConnected: true, isInternetReachable: true }),
    "unavailable",
  );
  assert.equal(
    loadProblem(false, { isConnected: true, isInternetReachable: null }),
    "unavailable",
  );
  assert.equal(loadProblem(false, { isConnected: true }), "unavailable");
  // No network, airplane mode, or a network without internet (Android: not validated).
  assert.equal(
    loadProblem(false, { isConnected: false, isInternetReachable: false }),
    "offline",
  );
  assert.equal(loadProblem(false, { isConnected: false }), "offline");
  assert.equal(
    loadProblem(false, { isConnected: true, isInternetReachable: false }),
    "offline",
  );
  // Not known: the old text.
  assert.equal(loadProblem(false, null), "offline");
  assert.equal(loadProblem(false, {}), "offline");
  assert.equal(
    loadProblem(false, { isConnected: null, isInternetReachable: null }),
    "offline",
  );
});

test("each problem has its texts in the 8 languages, and they differ", () => {
  const spec = JSON.parse(
    readFileSync(
      new URL("../../../scripts/i18n/specs/74-app.json", import.meta.url),
      "utf8",
    ),
  ) as Record<string, { manual?: Record<string, string> }>;
  const keys = [
    ...Object.values(LOAD_PROBLEM_TEXT),
    ...Object.values(SAVED_COPY_TEXT),
  ];
  for (const key of keys) {
    const texts = spec[key]?.manual;
    assert.ok(texts, key);
    for (const lang of ["fr", "en", "es", "pt", "de", "ru", "zh", "ar"])
      assert.ok(texts[lang]?.trim(), `${key} ${lang}`);
  }
  assert.notEqual(LOAD_PROBLEM_TEXT.offline, LOAD_PROBLEM_TEXT.unavailable);
  assert.notEqual(SAVED_COPY_TEXT.offline, SAVED_COPY_TEXT.unavailable);
  assert.equal(
    spec["app.unavailable"]?.manual?.en,
    "Contactfoot is not available right now. Try again in a few minutes.",
  );
});

test("only the server's errors (5xx) cover a page; the website's 4xx pages show", () => {
  for (const s of [500, 502, 503, 504, 508, 599])
    assert.equal(isServerError(s), true, String(s));
  for (const s of [
    200,
    301,
    403,
    404,
    419,
    429,
    499,
    600,
    0,
    Number.NaN,
    500.5,
  ])
    assert.equal(isServerError(s), false, String(s));
});

const focus = (pool: WebViewPool, ...ids: string[]) =>
  ids.reduce((p, id) => poolFocus(poolBlur(p, p.focused ?? ""), id), pool);

test("at most two WebViews: the one on screen and the one used just before", () => {
  assert.equal(MAX_LIVE_WEBVIEWS, 2);
  let pool = focus(EMPTY_POOL, "opps");
  assert.deepEqual(pool.live, ["opps"]);
  pool = focus(pool, "space");
  assert.deepEqual(pool.live, ["space", "opps"]);
  pool = focus(pool, "network");
  assert.deepEqual(pool.live, ["network", "space"]);
  assert.equal(isLive(pool, "opps"), false);
  // Back to Opportunities: opened again; My space (least recently used) is released.
  pool = focus(pool, "opps");
  assert.deepEqual(pool.live, ["opps", "network"]);
  assert.deepEqual(pool.order, ["opps", "network", "space"]);
  assert.equal(isLive(pool, "space"), false);
  // Going back to the tab used just before: nothing reloads.
  pool = focus(pool, "network");
  assert.deepEqual(pool.live, ["network", "opps"]);
});

test("Home or the Menu on screen: the two last WebViews stay; a released one is not revived in the background", () => {
  let pool = focus(EMPTY_POOL, "opps", "space", "network");
  pool = poolBlur(pool, "network");
  assert.equal(pool.focused, null);
  assert.deepEqual(pool.live, ["network", "space"]);
  pool = poolTrim(pool); // memory warning on Home: all released
  assert.deepEqual(pool.live, []);
  pool = focus(pool, "opps");
  assert.deepEqual(pool.live, ["opps"]);
  assert.equal(isLive(pool, "network"), false);
});

test("a memory warning keeps only the one on screen", () => {
  let pool = focus(EMPTY_POOL, "opps", "space");
  pool = poolTrim(pool);
  assert.deepEqual(pool.live, ["space"]);
  assert.equal(isLive(pool, "opps"), false);
  pool = focus(pool, "page");
  assert.deepEqual(pool.live, ["page", "space"]);
});

test("a Menu page above the tabs: the tab below stays; closing the page forgets it", () => {
  let pool = focus(EMPTY_POOL, "space", "network");
  pool = focus(pool, "page:plans");
  assert.deepEqual(pool.live, ["page:plans", "network"]);
  pool = poolRemove(poolBlur(pool, "page:plans"), "page:plans");
  assert.deepEqual(pool.order, ["network", "space"]);
  assert.deepEqual(pool.live, ["network"]);
  assert.equal(pool.focused, null);
  pool = focus(pool, "network");
  assert.deepEqual(pool.live, ["network"]);
  assert.equal(poolRemove(pool, "unknown"), pool);
  // A screen not seen yet keeps its WebView until it is placed.
  assert.equal(isLive(pool, "new"), true);
});

test("blur of a screen that is not on screen changes nothing; a limit under 1 still keeps the one on screen", () => {
  const pool = focus(EMPTY_POOL, "opps", "space");
  assert.equal(poolBlur(pool, "opps"), pool);
  assert.deepEqual(poolFocus(pool, "network", 0).live, ["network"]);
  assert.deepEqual(poolFocus(pool, "network", 3).live, [
    "network",
    "space",
    "opps",
  ]);
});
