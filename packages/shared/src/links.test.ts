// Run: node --test packages/shared/src/links.test.ts   (Node 23.6+ runs TypeScript directly)
import assert from "node:assert/strict";
import { test } from "node:test";
import { isSameSite, opensNewTab } from "./links.ts";

const page = "https://testcaresortwork.co.in/ContactFoot/compare-offers";

test("same-site links: relative paths, the subfolder, the same origin with a query", () => {
  assert.equal(isSameSite("/ContactFoot/protect", page), true);
  assert.equal(isSameSite("passport", page), true);
  assert.equal(
    isSameSite("https://testcaresortwork.co.in/ContactFoot/news/3?x=1#a", page),
    true,
  );
});

test("other sites, other schemes, other ports and broken links are not the same site", () => {
  assert.equal(
    isSameSite("https://legal.fifa.com/transfer-system/agents", page),
    false,
  );
  assert.equal(
    isSameSite("http://testcaresortwork.co.in/ContactFoot/protect", page),
    false,
  );
  assert.equal(
    isSameSite("https://testcaresortwork.co.in:8443/ContactFoot/protect", page),
    false,
  );
  assert.equal(isSameSite("https://www.youtube.com/watch?v=abc", page), false);
  assert.equal(isSameSite("mailto:contact@contactfoot.app", page), false);
  assert.equal(isSameSite("javascript:alert(1)", page), false);
  assert.equal(isSameSite("http://[bad", page), false);
  assert.equal(isSameSite("/protect", "not a url"), false);
});

test("in the app a same-site link opens in the same view; other sites and the website keep the new tab", () => {
  assert.equal(opensNewTab("/ContactFoot/protect", page, true), false);
  assert.equal(
    opensNewTab(
      "https://testcaresortwork.co.in/ContactFoot/news/3",
      page,
      true,
    ),
    false,
  );
  assert.equal(
    opensNewTab("https://www.youtube.com/watch?v=abc", page, true),
    true,
  );
  assert.equal(opensNewTab("/ContactFoot/protect", page, false), true);
  assert.equal(
    opensNewTab("https://www.youtube.com/watch?v=abc", page, false),
    true,
  );
});
