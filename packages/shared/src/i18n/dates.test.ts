// Run: node --test packages/shared/src/i18n/dates.test.ts   (Node 23.6+ runs TypeScript directly)
import assert from "node:assert/strict";
import { test } from "node:test";
import { longDate, otherYear, shortDate } from "./dates.ts";

const now = new Date(2026, 11, 22, 10, 0, 0); // 22 Dec 2026

test("B121: a date in the current year has no year", () => {
  assert.equal(shortDate("2026-10-23", "en-GB", { now }), "23 Oct");
  assert.equal(shortDate("2026-01-01", "fr-FR", { now }), "1 janv.");
});

test("B121: a date in another year shows the year", () => {
  assert.equal(shortDate("2027-10-23", "en-GB", { now }), "23 Oct 2027");
  assert.equal(shortDate("2025-12-31", "en-GB", { now }), "31 Dec 2025");
  assert.match(shortDate("2027-10-23", "fr-FR", { now }), /2027/);
  assert.match(shortDate("2027-10-23", "ar", { now }), /٢٠٢٧|2027/);
  assert.match(shortDate("2027-10-23", "zh-CN", { now }), /2027/);
});

test("weekday option keeps the rule", () => {
  assert.equal(
    shortDate("2027-01-21", "en-GB", { weekday: true, now }),
    "Thu, 21 Jan 2027",
  );
  assert.equal(
    shortDate("2026-12-24", "en-GB", { weekday: true, now }),
    "Thu 24 Dec",
  );
});

test('a Y-m-d day never moves to the day before, Date and ISO inputs work, bad input gives ""', () => {
  assert.equal(shortDate("2027-03-01", "en-GB", { now }), "1 Mar 2027");
  assert.equal(shortDate(new Date(2026, 4, 9, 15), "en-GB", { now }), "9 May");
  assert.equal(
    shortDate(new Date(2027, 4, 9, 15).toISOString(), "en-GB", { now }),
    "9 May 2027",
  );
  assert.equal(shortDate("not a date", "en-GB", { now }), "");
});

test("B121: otherYear gives the year only for another year", () => {
  assert.equal(otherYear("2026-01-21", "en-GB", now), "");
  assert.equal(otherYear("2027-01-21", "en-GB", now), "2027");
  assert.equal(otherYear("bad", "en-GB", now), "");
});

test("B255: longDate always shows the year (legal pages)", () => {
  assert.equal(longDate("2026-12-28", "en-GB"), "28 December 2026");
  assert.match(longDate("2026-12-28", "fr-FR"), /28 décembre 2026/);
  assert.match(longDate("2026-12-28", "ar"), /2026|٢٠٢٦/);
  assert.match(longDate("2026-12-28", "zh-CN"), /2026/);
  assert.equal(longDate("not a date", "en-GB"), "");
});
