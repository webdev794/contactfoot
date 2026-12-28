// Run: node --test packages/shared/src/appUi.test.ts   (Node 23.6+ runs TypeScript directly)
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import {
  APP_FONT_FAMILIES,
  appFontStyle,
  homeNumbersToSave,
  mayRestartForDirection,
  nearestWeight,
  readSavedHomeNumbers,
  RESTART_GUARD_MS,
  labelWidthEm,
  TAB_BAR,
  TAB_LABEL_MIN_SIZE,
  tabBarHeight,
  tabLabelFont,
} from "./appUi.ts";

test("Latin-script languages use the website's Barlow fonts, one family per weight", () => {
  for (const locale of ["fr", "en", "es", "pt", "de"]) {
    assert.deepEqual(appFontStyle(locale, "sans", "400", true), {
      fontFamily: "Barlow_400Regular",
      fontWeight: "400",
    });
    assert.deepEqual(appFontStyle(locale, "sans", "600", true), {
      fontFamily: "Barlow_600SemiBold",
      fontWeight: "400",
    });
    assert.deepEqual(appFontStyle(locale, "sans", "700", true), {
      fontFamily: "Barlow_700Bold",
      fontWeight: "400",
    });
    assert.deepEqual(appFontStyle(locale, "display", "800", true), {
      fontFamily: "BarlowCondensed_800ExtraBold",
      fontWeight: "400",
    });
  }
  // Weights not bundled take the nearest one (a tie goes to the heavier).
  assert.equal(
    appFontStyle("fr", "sans", "500", true).fontFamily,
    "Barlow_600SemiBold",
  );
  assert.equal(
    appFontStyle("fr", "sans", "800", true).fontFamily,
    "Barlow_700Bold",
  );
  assert.equal(
    appFontStyle("fr", "display", "700", true).fontFamily,
    "BarlowCondensed_800ExtraBold",
  );
  assert.equal(
    appFontStyle("fr", "display", "400", true).fontFamily,
    "BarlowCondensed_600SemiBold",
  );
  assert.equal(nearestWeight(["400", "600"], "500"), "600");
});

test("Russian, Chinese and Arabic keep the phone's font; so does every language before the fonts load", () => {
  for (const locale of ["ru", "zh", "ar"]) {
    assert.deepEqual(appFontStyle(locale, "sans", "600", true), {
      fontWeight: "600",
    });
    assert.deepEqual(appFontStyle(locale, "display", "800", true), {
      fontWeight: "800",
    });
  }
  assert.deepEqual(appFontStyle("fr", "sans", "700", false), {
    fontWeight: "700",
  });
});

test("every bundled family name matches its weight", () => {
  for (const [role, families] of Object.entries(APP_FONT_FAMILIES)) {
    for (const [weight, family] of Object.entries(families)) {
      assert.match(family!, role === "sans" ? /^Barlow_/ : /^BarlowCondensed_/);
      assert.ok(family!.includes(`_${weight}`), family);
    }
  }
});

test("B249: the tab labels fit under their icons", () => {
  const free =
    TAB_BAR.height - TAB_BAR.border - 2 * TAB_BAR.itemPadding - TAB_BAR.iconBox;
  assert.ok(
    free >= TAB_BAR.labelLineHeight,
    `${free} px for a ${TAB_BAR.labelLineHeight} px line`,
  );
  assert.ok(TAB_BAR.labelLineHeight >= Math.ceil(TAB_BAR.labelFontSize * 1.25));
  assert.equal(tabBarHeight(0), TAB_BAR.height);
  assert.equal(tabBarHeight(34), TAB_BAR.height + 34);
  assert.equal(tabBarHeight(-5), TAB_BAR.height);
  assert.equal(tabBarHeight(Number.NaN), TAB_BAR.height);
  // Bigger text on the phone: the bar grows with the label, up to maxFontScale.
  for (const scale of [1.15, 1.3, TAB_BAR.maxFontScale]) {
    const h = tabBarHeight(0, scale);
    assert.ok(
      h - TAB_BAR.border - 2 * TAB_BAR.itemPadding - TAB_BAR.iconBox >=
        TAB_BAR.labelLineHeight * scale,
      `${scale}`,
    );
  }
  assert.equal(tabBarHeight(0, 3), tabBarHeight(0, TAB_BAR.maxFontScale));
  assert.equal(tabBarHeight(0, 0.85), TAB_BAR.height);
});

test("the Home numbers are kept with their date and read back", () => {
  const now = new Date("2026-12-28T10:00:00Z");
  const raw = homeNumbersToSave(
    { open_offers: 14, countries_covered: 9, new_today: 0 },
    now,
  );
  assert.deepEqual(readSavedHomeNumbers(raw, now), {
    stats: { open_offers: 14, countries_covered: 9, new_today: 0 },
    savedAt: "2026-12-28T10:00:00.000Z",
  });
  // A phone clock set back a little still shows them.
  assert.ok(readSavedHomeNumbers(raw, new Date("2026-12-28T09:00:00Z")));
});

test("saved Home numbers that are not what the app saved are ignored", () => {
  const now = new Date("2026-12-28T10:00:00Z");
  const ok = { open_offers: 1, countries_covered: 2, new_today: 3 };
  const bad = [
    null,
    "",
    "not json",
    "null",
    "[]",
    "12",
    JSON.stringify({ stats: ok }),
    JSON.stringify({ stats: ok, savedAt: "yesterday" }),
    JSON.stringify({ stats: ok, savedAt: "2026-12-30T10:00:00Z" }),
    JSON.stringify({
      stats: { ...ok, new_today: -1 },
      savedAt: now.toISOString(),
    }),
    JSON.stringify({
      stats: { ...ok, new_today: 1.5 },
      savedAt: now.toISOString(),
    }),
    JSON.stringify({
      stats: { ...ok, new_today: "3" },
      savedAt: now.toISOString(),
    }),
    JSON.stringify({
      stats: { open_offers: 1, countries_covered: 2 },
      savedAt: now.toISOString(),
    }),
  ];
  for (const raw of bad)
    assert.equal(readSavedHomeNumbers(raw, now), null, String(raw));
});

test("the app restarts by itself for a new direction, but not twice within a minute", () => {
  const now = new Date("2026-12-28T10:00:00Z");
  assert.equal(mayRestartForDirection(null, now), true);
  assert.equal(mayRestartForDirection("", now), true);
  assert.equal(mayRestartForDirection("garbage", now), true);
  assert.equal(
    mayRestartForDirection(new Date(now.getTime() - 5_000).toISOString(), now),
    false,
  );
  assert.equal(
    mayRestartForDirection(
      new Date(now.getTime() - RESTART_GUARD_MS + 1).toISOString(),
      now,
    ),
    false,
  );
  assert.equal(
    mayRestartForDirection(
      new Date(now.getTime() - RESTART_GUARD_MS).toISOString(),
      now,
    ),
    true,
  );
  assert.equal(
    mayRestartForDirection(
      new Date(now.getTime() - 3_600_000).toISOString(),
      now,
    ),
    true,
  );
});

test("B253: the five tab labels fit a 360 dp wide phone in every language", () => {
  // Real widths (em) of Barlow Regular, measured from the font file: the estimate is never narrower.
  for (const [label, real] of [
    ["Opportunities", 5.84],
    ["Oportunidades", 6.27],
    ["Mein Bereich", 5.45],
    ["Mon espace", 4.97],
  ] as const) {
    const em = labelWidthEm(label, true);
    assert.ok(em >= real && em <= real * 1.1, `${label}: ${em}`);
  }
  // The phone's font (Roboto / Noto) is guessed wider than Barlow.
  assert.ok(labelWidthEm("Offers", false) > labelWidthEm("Offers", true));
  assert.equal(labelWidthEm("我的空间", false), 4);

  for (const locale of ["fr", "en", "es", "pt", "de", "ru", "ar", "zh"]) {
    const t: Record<string, string> = JSON.parse(
      readFileSync(
        new URL(`./i18n/locales/${locale}.json`, import.meta.url),
        "utf8",
      ),
    );
    const labels = [
      "nav.home",
      "app.tab_opportunities",
      "app.tab_my_space",
      "nav.network",
      "header.menu",
    ].map((key) => {
      assert.ok(t[key], `${locale} ${key}`);
      return t[key];
    });
    const barlow = !["ru", "zh", "ar"].includes(locale);
    for (const width of [360, 320]) {
      const { fontSize, lineHeight } = tabLabelFont(labels, width, 1, barlow);
      // At 360 dp the labels stay at least 10 px; at 320 dp at least the smallest size.
      assert.ok(
        fontSize >= (width === 360 ? 10 : TAB_LABEL_MIN_SIZE),
        `${locale} ${width}: ${fontSize}`,
      );
      assert.ok(fontSize <= TAB_BAR.labelFontSize);
      assert.ok(lineHeight <= TAB_BAR.labelLineHeight);
      const room = width / 5 - 2 * TAB_BAR.itemPadding;
      for (const label of labels) {
        assert.ok(
          labelWidthEm(label, barlow) * fontSize <= room,
          `${locale} ${width} ${label}`,
        );
      }
    }
    // If the brand fonts fail to load (the phone's font, guessed wider): smaller, never below the smallest size.
    assert.ok(
      tabLabelFont(labels, 360, 1, false).fontSize >= TAB_LABEL_MIN_SIZE,
      `${locale} system font`,
    );
  }
});

test("B253: the tab label follows the phone's text size within the bar's height", () => {
  const labels = ["Home", "Offers", "My space", "Network", "Menu"];
  assert.deepEqual(tabLabelFont(labels, 412), { fontSize: 11, lineHeight: 14 });
  assert.equal(tabLabelFont(labels, 1000, 1.3).fontSize, 14.25);
  assert.equal(tabLabelFont(labels, 1000, 3).fontSize, 15.25);
  assert.equal(tabLabelFont(labels, 1000, 0.85).fontSize, 9.25);
  // Bigger text on a narrow phone: as large as fits, never below the smallest size.
  assert.ok(tabLabelFont(labels, 360, 1.4).fontSize < 15.4);
  assert.equal(
    tabLabelFont(["Moё пространство в приложении"], 60, 1).fontSize,
    TAB_LABEL_MIN_SIZE,
  );
  // Bad input keeps the normal size.
  assert.equal(tabLabelFont(labels, Number.NaN, Number.NaN).fontSize, 11);
  assert.equal(tabLabelFont([], 360).fontSize, 11);
  for (const scale of [1, 1.2, 1.4, 2]) {
    const { lineHeight } = tabLabelFont(labels, 1000, scale);
    const room =
      tabBarHeight(0, scale) -
      TAB_BAR.border -
      2 * TAB_BAR.itemPadding -
      TAB_BAR.iconBox;
    assert.ok(lineHeight <= room, `${scale}: ${lineHeight} > ${room}`);
  }
});
