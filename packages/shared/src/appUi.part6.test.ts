// Run: node --test packages/shared/src/appUi.part6.test.ts   (phone app part 6: Home's newest offers and next trial
// days, small phones (320 dp), the new-version notice)
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import {
  compareVersions,
  HEADER,
  headerLayout,
  HOME_CARD,
  homeCardLayout,
  homeFeedToSave,
  homeNumbersToSave,
  labelWidthEm,
  parseVersion,
  readHomeFeed,
  readSavedHomeFeed,
  readSavedHomeNumbers,
  safeDownloadUrl,
  SYSTEM_FONT_LOCALES,
  TAB_BAR,
  TAB_LABEL_MIN_SIZE,
  tabLabelFont,
  updateNotice,
} from "./appUi.ts";

const LOCALES = ["fr", "en", "es", "pt", "de", "ru", "zh", "ar"] as const;
const catalog = (l: string): Record<string, string> =>
  JSON.parse(
    readFileSync(new URL(`./i18n/locales/${l}.json`, import.meta.url), "utf8"),
  );

const API_ANSWER = {
  stats: { open_offers: 12, countries_covered: 5, new_today: 2 },
  lang: "fr",
  offers: [
    {
      id: 41,
      role: "player",
      position: "striker",
      type: "trial",
      level: "second_tier",
      club: "FC Rivière-Nord",
      city: "Dakar",
      country: "SN",
      country_name: "Sénégal",
      age_min: 18,
      age_max: 23,
      deadline: "2027-01-20",
      is_womens: true,
    },
  ],
  trial_days: [
    {
      id: 7,
      title: "Journée de détection U19",
      club: "Académie Horizon",
      city: "Abidjan",
      country: "CI",
      country_name: "Côte d’Ivoire",
      date: "2027-01-05",
      time: "09:00",
      position: null,
      age_min: 16,
      age_max: null,
      is_womens: false,
      spots_left: 4,
    },
  ],
  app: {
    latest_version: "1.1.0",
    download_url:
      "https://testcaresortwork.co.in/ContactFoot/downloads/contactfoot.apk",
  },
};

test("reads the API's answer: numbers, cards and the release block", () => {
  const feed = readHomeFeed(API_ANSWER);
  assert.deepEqual(feed.stats, API_ANSWER.stats);
  assert.deepEqual(feed.offers, [
    {
      id: 41,
      role: "player",
      position: "striker",
      type: "trial",
      level: "second_tier",
      club: "FC Rivière-Nord",
      city: "Dakar",
      country: "SN",
      countryName: "Sénégal",
      ageMin: 18,
      ageMax: 23,
      deadline: "2027-01-20",
      womens: true,
    },
  ]);
  assert.deepEqual(feed.trialDays, [
    {
      id: 7,
      title: "Journée de détection U19",
      club: "Académie Horizon",
      city: "Abidjan",
      country: "CI",
      countryName: "Côte d’Ivoire",
      date: "2027-01-05",
      time: "09:00",
      position: null,
      ageMin: 16,
      ageMax: null,
      womens: false,
      spotsLeft: 4,
    },
  ]);
  assert.deepEqual(feed.app, {
    latestVersion: "1.1.0",
    downloadUrl:
      "https://testcaresortwork.co.in/ContactFoot/downloads/contactfoot.apk",
  });
});

test("an answer without lists (an older website) gives empty lists and no notice", () => {
  const feed = readHomeFeed({
    stats: { open_offers: 3, countries_covered: 1, new_today: 0 },
  });
  assert.deepEqual(feed.offers, []);
  assert.deepEqual(feed.trialDays, []);
  assert.deepEqual(feed.app, { latestVersion: null, downloadUrl: null });
  assert.deepEqual(readHomeFeed(null).stats, {
    open_offers: 0,
    countries_covered: 0,
    new_today: 0,
  });
  assert.deepEqual(readHomeFeed("<html>").offers, []);
});

test("drops broken cards, keeps at most 3, cleans texts and codes", () => {
  const offers = [
    { id: "5" },
    { id: -1 },
    {
      id: 1,
      position: "Striker!",
      country: "sn",
      club: "A\u202eB\nC",
      city: "x".repeat(200),
      age_min: 120,
      deadline: "2027-13-45",
    },
    { id: 2 },
    { id: 3 },
    { id: 4 },
  ];
  const days = [
    { id: 9 },
    { id: 10, date: "2027-01-05", time: "25:00", spots_left: -3 },
  ];
  const feed = readHomeFeed({ offers, trial_days: days });
  assert.deepEqual(
    feed.offers?.map((o) => o.id),
    [1, 2, 3],
  );
  const first = feed.offers![0]!;
  assert.equal(first.position, null);
  assert.equal(first.country, null);
  assert.equal(first.club, "A B C");
  assert.equal(first.city.length, 80);
  assert.equal(first.ageMin, null);
  assert.equal(first.deadline, null);
  // A trial day needs its date.
  assert.deepEqual(
    feed.trialDays?.map((d) => d.id),
    [10],
  );
  assert.equal(feed.trialDays![0]!.time, null);
  assert.equal(feed.trialDays![0]!.spotsLeft, 0);
});

test("Home's save keeps the cards for offline, and older saves (numbers only) still read", () => {
  const now = new Date("2026-12-28T10:00:00Z");
  const feed = readHomeFeed(API_ANSWER);
  const raw = homeFeedToSave(feed, "fr", now);
  const saved = readSavedHomeFeed(raw, now);
  assert.ok(saved);
  assert.equal(saved.locale, "fr");
  assert.equal(saved.savedAt, now.toISOString());
  assert.deepEqual(saved.feed, feed);
  // The numbers' reader (part 3) still reads the new save.
  assert.deepEqual(readSavedHomeNumbers(raw, now)?.stats, feed.stats);
  // A save of an older app: numbers only, the lists unknown (null: Home shows no list rather than "none").
  const old = readSavedHomeFeed(homeNumbersToSave(feed.stats, now), now);
  assert.deepEqual(old?.feed.stats, feed.stats);
  assert.equal(old?.feed.offers, null);
  assert.equal(old?.feed.trialDays, null);
  assert.equal(readSavedHomeFeed("not json", now), null);
  assert.equal(readSavedHomeFeed(null, now), null);
});

test("version numbers compare number by number", () => {
  assert.deepEqual(parseVersion(" 1.2.0 "), [1, 2, 0]);
  assert.equal(parseVersion("v1.2"), null);
  assert.equal(parseVersion("1.2.0-beta"), null);
  assert.equal(parseVersion("1.2.3.4.5"), null);
  assert.equal(parseVersion(""), null);
  assert.equal(parseVersion(12), null);
  assert.equal(compareVersions("1.0.0", "1.1.0"), -1);
  assert.equal(compareVersions("1.2", "1.2.0"), 0);
  assert.equal(compareVersions("1.9.0", "1.10.0"), -1); // not compared as text
  assert.equal(compareVersions("2.0", "1.99.99"), 1);
  assert.equal(compareVersions("1.0.0", "1.0.0.1"), -1);
  assert.equal(compareVersions("1.0.0", "x"), null);
});

test("download addresses: http(s) only", () => {
  assert.equal(
    safeDownloadUrl(" https://example.com/a.apk "),
    "https://example.com/a.apk",
  );
  assert.equal(
    safeDownloadUrl("http://192.168.1.5:8000/a.apk"),
    "http://192.168.1.5:8000/a.apk",
  );
  for (const bad of [
    "javascript:alert(1)",
    "intent://x",
    "file:///sdcard/a.apk",
    "ftp://x/a.apk",
    "https://",
    "https://a b/c",
    "//example.com/a.apk",
    `https://e.com/${"a".repeat(500)}`,
    null,
  ]) {
    assert.equal(safeDownloadUrl(bad), null, String(bad));
  }
});

test("the new-version notice: only for an older app, with an address, until hidden for that version", () => {
  const release = {
    latestVersion: "1.1.0",
    downloadUrl: "https://example.com/contactfoot.apk",
  };
  assert.deepEqual(updateNotice("1.0.0", release, null), {
    version: "1.1.0",
    url: "https://example.com/contactfoot.apk",
  });
  assert.equal(updateNotice("1.1.0", release, null), null); // up to date
  assert.equal(updateNotice("1.1", release, null), null); // the same version written shorter
  assert.equal(updateNotice("1.2.0", release, null), null); // newer (a test build)
  assert.equal(updateNotice("1.0.0", release, "1.1.0"), null); // hidden for this version
  assert.equal(updateNotice("1.0.0", release, "1.1"), null);
  // Hidden for an older version: a newer one shows again.
  assert.deepEqual(
    updateNotice("1.0.0", { ...release, latestVersion: "1.2.0" }, "1.1.0")
      ?.version,
    "1.2.0",
  );
  // Nothing set on the server, no address, an unreadable own version: no notice.
  assert.equal(
    updateNotice("1.0.0", { latestVersion: null, downloadUrl: null }, null),
    null,
  );
  assert.equal(
    updateNotice("1.0.0", { ...release, downloadUrl: null }, null),
    null,
  );
  assert.equal(
    updateNotice(
      "1.0.0",
      { ...release, downloadUrl: "javascript:alert(1)" },
      null,
    ),
    null,
  );
  assert.equal(updateNotice(undefined, release, null), null);
  assert.equal(updateNotice("", release, null), null);
});

test("the header fits on a 320 dp phone: logo, Share, bell and language without overlap", () => {
  for (const width of [280, 300, 320, 339, 340, 360, 390, 412, 800]) {
    for (const scale of [1, 1.15, 1.3, 1.4, 2]) {
      const h = headerLayout(width, scale);
      const used =
        HEADER.titleMargin +
        h.logoWidth +
        HEADER.titleMargin +
        HEADER.gap +
        h.buttonsWidth;
      if (width >= 300)
        assert.ok(used <= width, `${width} dp ×${scale}: ${used}`);
      assert.ok(
        h.logoWidth >= HEADER.minLogoWidth && h.logoWidth <= HEADER.logoWidth,
      );
      // The logo keeps its shape.
      assert.ok(
        Math.abs(
          h.logoHeight / h.logoWidth - HEADER.logoHeight / HEADER.logoWidth,
        ) < 0.01,
      );
    }
  }
  // Below 340 dp the logo is smaller and the language button's margins shrink; from 340 dp the usual header.
  assert.equal(headerLayout(320).logoWidth, HEADER.narrowLogoWidth);
  assert.equal(headerLayout(320).languageMargin, HEADER.narrowLanguageMargin);
  assert.equal(headerLayout(360).logoWidth, HEADER.logoWidth);
  assert.equal(headerLayout(360).languageMargin, HEADER.languageMargin);
  assert.equal(headerLayout(Number.NaN).logoWidth, HEADER.logoWidth);
});

test("the tab labels fit on a 320 dp phone in the 8 languages (no '…')", () => {
  for (const locale of LOCALES) {
    const t = catalog(locale);
    const labels = [
      t["nav.home"],
      t["app.tab_opportunities"],
      t["app.tab_my_space"],
      t["nav.network"],
      t["header.menu"],
    ];
    assert.ok(
      labels.every((l) => typeof l === "string" && l.length > 0),
      locale,
    );
    const barlow = !SYSTEM_FONT_LOCALES.includes(locale);
    const font = tabLabelFont(labels as string[], 320, 1, barlow);
    const tab = 320 / labels.length - 2 * TAB_BAR.itemPadding - 2;
    assert.ok(
      font.fontSize >= TAB_LABEL_MIN_SIZE,
      `${locale}: ${font.fontSize}`,
    );
    for (const label of labels as string[]) {
      assert.ok(
        labelWidthEm(label, barlow) * font.fontSize <= tab,
        `${locale} "${label}" at ${font.fontSize} px`,
      );
    }
  }
});

test("Home's cards at 320 dp: one column, the trial day's date box beside the text, text room kept", () => {
  const small = homeCardLayout(320);
  assert.equal(small.contentWidth, 320 - 2 * HOME_CARD.screenPadding);
  assert.equal(small.serviceColumns, 1);
  assert.equal(small.dateBeside, true);
  assert.ok(small.textWidth >= HOME_CARD.minText);
  // Bigger text on a small phone: the date box goes above the text, which keeps the card's whole width.
  const big = homeCardLayout(320, 1.4);
  assert.equal(big.dateBeside, false);
  assert.equal(
    big.textWidth,
    320 -
      2 * HOME_CARD.screenPadding -
      2 * HOME_CARD.panelPadding -
      2 * HOME_CARD.cardPadding,
  );
  for (const width of [280, 320, 360, 412, 600, 1200]) {
    for (const scale of [1, 1.4]) {
      const l = homeCardLayout(width, scale);
      assert.ok(
        l.textWidth >= HOME_CARD.minText || width < 320,
        `${width} ×${scale}`,
      );
      assert.ok(
        l.textWidth + (l.dateBeside ? l.dateBox + HOME_CARD.gap : 0) <=
          l.contentWidth -
            2 * HOME_CARD.panelPadding -
            2 * HOME_CARD.cardPadding,
      );
    }
  }
  // Two service columns only where two 230 dp cards fit; never wider than the page's content width.
  assert.equal(homeCardLayout(600).serviceColumns, 2);
  assert.equal(
    homeCardLayout(1200).contentWidth,
    HOME_CARD.maxContentWidth - 2 * HOME_CARD.screenPadding,
  );
});

test("the new texts exist in the 8 languages", () => {
  const keys = [
    "app.next_trial_days",
    "app.no_trial_days",
    "app.all_offers",
    "app.all_trial_days",
    "app.update_available",
    "app.update_download",
    "app.update_later",
  ];
  for (const locale of LOCALES) {
    const t = catalog(locale);
    for (const key of keys)
      assert.ok(
        typeof t[key] === "string" && t[key]!.trim() !== "",
        `${locale} ${key}`,
      );
  }
});
