// Accessibility audit of the website (launch gate "Accessibility: 44 px targets, contrast, screen-reader labels, font
// scaling"; notes/accessibility.md). Opens every page of backend/routes/pages.json plus Settings, sign-in pages,
// Notifications and the Administration tabs, as a guest and as the demo roles, at 360 px and 1280 px, in en / ar (fr
// spot check), light and dark, and writes the problems it finds.
//
// Tools: Playwright and axe-core are NOT in the project's package.json. They come from E:\tools\webkit-check
// (`npm install axe-core` there once; browsers in E:\tools\ms-playwright). Another folder: set A11Y_TOOLS.
//
// Run it against your OWN local server on a database COPY (never the owner's database, never `php artisan serve`):
//   PowerShell, after `. .\dev-shell.ps1`:
//     $env:PLAYWRIGHT_BROWSERS_PATH='E:\tools\ms-playwright'
//     node scripts/a11y/audit.mjs --base http://127.0.0.1:8510,http://127.0.0.1:8511 --out <scratch dir> [--quick] [--only /plans,/messages]
//   One base per `php -S` server (each server answers one request at a time, so several make it faster).
//   --quick: en at 360 and 1280 only (no ar / fr / dark / keyboard). --scale-only: only the 200 % text runs.
//   --roles player,coach: only the runs of these roles (a long audit in two shorter halves, under the heavy-job lock).
//   The public player card has a token in its address: add it with --only, e.g. --only /passport,/card/<token> (an
//   --only address that is not in the page lists is opened by every role).
// The demo logins (password "password") sign in on /login; signing in saves the browsing language on the account of the
// COPY. Output: <out>/results.json (every finding) and <out>/summary.md (counts per check, part 1 and part 2 pages).
//
// Checks (WCAG 2.2 AA plus the spec's 44 px rule):
//   targets   every link, button, field, checkbox, radio, select, tab: the area that answers a tap (measured with
//             elementFromPoint, so labels and invisible hit areas count) at least 44 x 44 below 768 px, 24 x 24 above;
//             links inside running text are left out (WCAG 2.5.8 inline exception).
//   axe       axe-core (wcag2a/aa, wcag21a/aa, wcag22aa, best-practice): names, labels, contrast, landmarks, headings…
//   page      one h1, html lang / dir, skip link first, named navs, icons hidden from screen readers.
//   scale     text at 200 % (every font size doubled, as the phone's text size setting) at 360 px: no sideways page
//             scroll, no text off screen or cut by its box.
//   keyboard  Tab through the page: a visible focus indicator on every stop, no trap.
//   motion    with prefers-reduced-motion: no endless animation, no autoplay video.
import { mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { createRequire } from "node:module";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const TOOLS = process.env.A11Y_TOOLS || "E:/tools/webkit-check";
const require = createRequire(join(TOOLS, "package.json"));
const { chromium } = require("playwright");
const AXE = readFileSync(require.resolve("axe-core/axe.min.js"), "utf8");

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), "../..");
const args = Object.fromEntries(
  process.argv
    .slice(2)
    .map((a, i, all) =>
      a.startsWith("--")
        ? [
            a.slice(2),
            all[i + 1] && !all[i + 1].startsWith("--") ? all[i + 1] : true,
          ]
        : null,
    )
    .filter(Boolean),
);
const BASES = String(args.base || "http://127.0.0.1:8510").split(",");
const OUT = resolve(String(args.out || "a11y-out"));
const QUICK = !!args.quick;
const SCALE_ONLY = !!args["scale-only"];
const ONLY = args.only ? String(args.only).split(",") : null;
const ONLY_ROLES = args.roles ? String(args.roles).split(",") : null;
mkdirSync(OUT, { recursive: true });

// Stream A's pages in this pass (notes/accessibility.md "Part 2 (stream A pages)"), and the public player card.
const PART2 = ["/passport", "/career", "/trial-days", "/admin/career-checks"];
const isPart2 = (path) => PART2.includes(path) || path.startsWith("/card/");

const sitePages = JSON.parse(
  readFileSync(join(ROOT, "backend/routes/pages.json"), "utf8"),
)
  .filter((p) => p.built)
  .map((p) => ({ path: p.path, club: !!p.clubOnly, admin: !!p.adminOnly }));
const extra = [
  ...[
    "/settings/profile",
    "/settings/password",
    "/settings/appearance",
    "/settings/emails",
  ].map((path) => ({ path, member: true })),
  ...["/login", "/register", "/forgot-password"].map((path) => ({
    path,
    guest: true,
  })),
  { path: "/app/notifications" },
  { path: "/privacy" },
  { path: "/account-deletion" },
  ...[
    "accounts",
    "reports",
    "guardians",
    "sponsor-texts",
    "news",
    "scores",
    "settings",
    "two-factor",
    "requests",
    "contracts",
    "career-checks",
  ].map((t) => ({ path: `/admin/${t}`, admin: true })),
];
const listed = [...sitePages, ...extra];
const ALL_PAGES = [
  ...listed.filter((p) => !ONLY || ONLY.includes(p.path)),
  ...(ONLY || [])
    .filter((path) => !listed.some((p) => p.path === path))
    .map((path) => ({ path })),
];

const ROLES = {
  guest: null,
  player: "test@example.com",
  club: "club@example.com",
  admin: "admin@example.com",
  coach: "coach@example.com",
  guardian: "guardian@example.com",
};

function pagesFor(role) {
  return ALL_PAGES.filter((p) => {
    if (p.guest) return role === "guest";
    if (p.member && role === "guest") return false;
    if (p.admin) return role === "admin";
    if (p.club) return role === "club";
    return true;
  });
}

// Runs: [role, width, lang, theme, checks]. Every run does targets + axe + page + motion.
const runs = [];
for (const role of Object.keys(ROLES)) {
  for (const width of [360, 1280]) {
    runs.push({
      role,
      width,
      lang: "en",
      theme: "light",
      keyboard: width === 1280,
      scale: width === 360,
    });
    if (!QUICK)
      runs.push({
        role,
        width,
        lang: "ar",
        theme: "light",
        scale: width === 360 && role === "guest",
      });
  }
}
if (SCALE_ONLY) runs.splice(0, runs.length, ...runs.filter((r) => r.scale));
if (!QUICK && !SCALE_ONLY) {
  for (const role of ["guest", "player", "club", "admin"])
    runs.push({ role, width: 360, lang: "en", theme: "dark" });
  for (const role of ["guest", "player"])
    runs.push({ role, width: 360, lang: "fr", theme: "light" });
  runs.push({ role: "guest", width: 1280, lang: "ar", theme: "dark" });
}
if (ONLY_ROLES)
  runs.splice(
    0,
    runs.length,
    ...runs.filter((r) => ONLY_ROLES.includes(r.role)),
  );

const findings = [];
const add = (run, path, check, rule, target, detail = "") =>
  findings.push({
    role: run.role,
    width: run.width,
    lang: run.lang,
    theme: run.theme,
    path,
    check,
    rule,
    target,
    detail,
  });

/* ------------------------------ checks run inside the page ------------------------------ */

function pageTargets(minSize) {
  const SEL =
    'a[href], button, input:not([type=hidden]), select, textarea, summary, [role=button], [role=tab], [role=link], [role=checkbox], [role=radio], [role=switch], [role=menuitem], [role=option], [tabindex]:not([tabindex="-1"])';
  const describe = (el) => {
    let s = el.tagName.toLowerCase();
    if (el.id) s += "#" + el.id;
    const name = (
      el.getAttribute("aria-label") ||
      el.textContent ||
      el.getAttribute("placeholder") ||
      el.getAttribute("name") ||
      ""
    )
      .trim()
      .replace(/\s+/g, " ");
    return `${s} "${name.slice(0, 40)}"`;
  };
  const visible = (el) => {
    const r = el.getBoundingClientRect();
    if (r.width < 2 || r.height < 2) return false;
    const cs = getComputedStyle(el);
    if (
      cs.visibility === "hidden" ||
      cs.display === "none" ||
      +cs.opacity === 0
    )
      return false;
    if (el.closest('[inert], [aria-hidden="true"]')) return false;
    return true;
  };
  // A link inside running text (WCAG 2.5.8 inline exception): inline box in a block that has other text.
  const inline = (el) => {
    if (el.tagName !== "A") return false;
    if (!getComputedStyle(el).display.startsWith("inline")) return false;
    const block = el.parentElement;
    if (!block) return false;
    const own = (el.textContent || "").trim().length;
    const all = (block.textContent || "").trim().length;
    return all > own + 3;
  };
  const owns = (el, hit) => {
    if (!hit) return false;
    if (el === hit || el.contains(hit)) return true;
    const label = hit.closest("label");
    if (label && (label.contains(el) || (el.id && label.htmlFor === el.id)))
      return true;
    return false;
  };
  const out = [];
  const els = [...document.querySelectorAll(SEL)].filter(
    (el) => !el.disabled && visible(el) && !el.matches(".sr-only"),
  );
  for (const el of els) {
    if (inline(el)) continue;
    // a control inside another counted control (an icon button in a link…) is measured on its own
    el.scrollIntoView({ block: "center", inline: "center" });
    const r = el.getBoundingClientRect();
    const cx = r.left + r.width / 2;
    const cy = r.top + r.height / 2;
    if (!owns(el, document.elementFromPoint(cx, cy))) {
      // covered (sticky bar, overlay): measure the box
      if (r.width < minSize - 0.5 || r.height < minSize - 0.5)
        out.push({
          target: describe(el),
          w: Math.round(r.width),
          h: Math.round(r.height),
          covered: true,
        });
      continue;
    }
    const reach = (dx, dy) => {
      let d = 0;
      while (d < 60) {
        const x = cx + dx * (d + 1);
        const y = cy + dy * (d + 1);
        if (x < 0 || y < 0 || x > innerWidth || y > innerHeight) break;
        if (!owns(el, document.elementFromPoint(x, y))) break;
        d += 1;
      }
      return d;
    };
    const w = reach(-1, 0) + reach(1, 0) + 1;
    const h = reach(0, -1) + reach(0, 1) + 1;
    if (w < minSize - 0.5 || h < minSize - 0.5)
      out.push({ target: describe(el), w, h });
  }
  window.scrollTo(0, 0);
  return out;
}

function pageStructure(expectRtl) {
  const out = [];
  const h1 = document.querySelectorAll("h1");
  const h1Visible = [...h1].filter((h) => h.getClientRects().length);
  if (h1Visible.length !== 1)
    out.push({ rule: "one-h1", target: `${h1Visible.length} h1` });
  const html = document.documentElement;
  if (!html.lang) out.push({ rule: "html-lang", target: "html" });
  if (expectRtl !== (html.dir === "rtl"))
    out.push({ rule: "html-dir", target: `dir=${html.dir}` });
  const appMode = !!document.querySelector("[data-app-mode]");
  const firstFocusable = document.querySelector(
    "a[href], button, input, select, textarea",
  );
  if (
    !appMode &&
    !(firstFocusable && firstFocusable.getAttribute("href") === "#main")
  )
    out.push({
      rule: "skip-link-first",
      target: firstFocusable ? firstFocusable.outerHTML.slice(0, 60) : "none",
    });
  if (!document.querySelector("main#main, main"))
    out.push({ rule: "main", target: "no main" });
  const navs = [...document.querySelectorAll("nav, [role=navigation]")];
  if (navs.length > 1)
    navs
      .filter(
        (n) =>
          !n.getAttribute("aria-label") && !n.getAttribute("aria-labelledby"),
      )
      .forEach((n) =>
        out.push({ rule: "nav-name", target: n.outerHTML.slice(0, 60) }),
      );
  // icons: an svg in a control without aria-hidden (read as "image" or noise)
  document.querySelectorAll("svg").forEach((s) => {
    if (
      s.closest('[aria-hidden="true"]') ||
      s.getAttribute("role") === "img" ||
      s.querySelector("title")
    )
      return;
    if (!s.getClientRects().length) return;
    out.push({
      rule: "svg-not-hidden",
      target:
        (s.getAttribute("class") || "svg").slice(0, 50) +
        " in " +
        (s.parentElement?.tagName.toLowerCase() || ""),
    });
  });
  return out;
}

function pageMotion() {
  const out = [];
  for (const a of document.getAnimations()) {
    const t = a.effect?.getTiming?.();
    if (a.playState === "running" && t && t.iterations === Infinity) {
      const el = a.effect.target;
      out.push({
        rule: "endless-animation",
        target: el
          ? el.tagName.toLowerCase() +
            "." +
            String(el.getAttribute("class") || "").slice(0, 50)
          : "?",
      });
    }
  }
  document
    .querySelectorAll("video[autoplay]")
    .forEach((v) =>
      out.push({ rule: "autoplay-video", target: v.outerHTML.slice(0, 60) }),
    );
  return out;
}

// Text at 200 %, as the phone's font-size setting does it (Android WebView / Chrome text zoom, Safari text size): every
// element's computed font size (and a line height in px) doubled, px and rem alike.
function pageScale() {
  const all = [...document.querySelectorAll("body *")];
  const before = all.map((el) => {
    const cs = getComputedStyle(el);
    return [parseFloat(cs.fontSize), cs.lineHeight];
  });
  all.forEach((el, i) => {
    el.style.setProperty("font-size", before[i][0] * 2 + "px", "important");
    if (before[i][1].endsWith("px"))
      el.style.setProperty(
        "line-height",
        parseFloat(before[i][1]) * 2 + "px",
        "important",
      );
  });
  const out = [];
  const vw = document.documentElement.clientWidth;
  const inScroller = (el) => {
    for (let p = el.parentElement; p; p = p.parentElement) {
      const ox = getComputedStyle(p).overflowX;
      if (ox === "auto" || ox === "scroll") return true;
    }
    return false;
  };
  if (document.documentElement.scrollWidth > vw + 1)
    out.push({
      rule: "page-scrolls-sideways",
      target: `${document.documentElement.scrollWidth} > ${vw}`,
    });
  const seen = new Set();
  for (const el of document.querySelectorAll("body *")) {
    if (
      !el.getClientRects().length ||
      el.closest('[aria-hidden="true"], .sr-only, svg')
    )
      continue;
    const cs = getComputedStyle(el);
    // visually hidden text (sr-only at some widths): 1 px box, read by screen readers only
    if (el.clientWidth <= 1 || cs.clip.startsWith("rect(0")) continue;
    const r = el.getBoundingClientRect();
    if (
      (r.right > vw + 1 || r.left < -1) &&
      !inScroller(el) &&
      cs.position !== "fixed" &&
      el.children.length === 0 &&
      el.textContent.trim()
    ) {
      const key = "off:" + el.tagName + el.textContent.trim().slice(0, 30);
      if (!seen.has(key)) {
        seen.add(key);
        out.push({
          rule: "text-off-screen",
          target: `${el.tagName.toLowerCase()} "${el.textContent.trim().slice(0, 40)}"`,
        });
      }
    }
    const clipX =
      ["hidden", "clip"].includes(cs.overflowX) &&
      el.scrollWidth > el.clientWidth + 2 &&
      cs.textOverflow !== "ellipsis";
    const clipY =
      ["hidden", "clip"].includes(cs.overflowY) &&
      el.scrollHeight > el.clientHeight + 2 &&
      !cs.webkitLineClamp?.match?.(/\d/);
    if (
      (clipX || clipY) &&
      el.textContent.trim() &&
      el !== document.body &&
      !el.matches("[data-app-mode], .overflow-x-clip, body > div") &&
      el.clientHeight > 0
    ) {
      const key = "clip:" + el.tagName + el.textContent.trim().slice(0, 30);
      if (!seen.has(key)) {
        seen.add(key);
        out.push({
          rule: clipX ? "text-cut-sideways" : "text-cut-height",
          target: `${el.tagName.toLowerCase()}.${String(el.getAttribute("class") || "").slice(0, 40)} "${el.textContent.trim().slice(0, 30)}"`,
        });
      }
    }
  }
  return out;
}

function focusState() {
  const el = document.activeElement;
  if (!el || el === document.body) return null;
  const cs = getComputedStyle(el);
  const outline =
    cs.outlineStyle !== "none" && parseFloat(cs.outlineWidth) >= 1;
  const ring = cs.boxShadow && cs.boxShadow !== "none";
  const r = el.getBoundingClientRect();
  let s = el.tagName.toLowerCase();
  if (el.id) s += "#" + el.id;
  const name = (
    el.getAttribute("aria-label") ||
    el.textContent ||
    el.getAttribute("name") ||
    ""
  )
    .trim()
    .replace(/\s+/g, " ")
    .slice(0, 40);
  // Tab past the page's last control leaves the page (browser bar): the focus then stays put, which is no trap. A date
  // field moves between its own parts with Tab.
  const tabbable = [
    ...document.querySelectorAll(
      'a[href], button, input:not([type=hidden]), select, textarea, summary, [tabindex]:not([tabindex="-1"])',
    ),
  ].filter(
    (x) =>
      !x.disabled &&
      x.getClientRects().length &&
      !x.closest("[inert], [hidden]"),
  );
  const last = tabbable.indexOf(el) >= tabbable.length - 1;
  const multipart =
    el.tagName === "INPUT" &&
    /^(date|time|month|week|datetime-local)$/.test(el.type);
  return {
    target: `${s} "${name}"`,
    shown: outline || ring,
    onScreen:
      r.bottom > 0 &&
      r.top < innerHeight &&
      r.right > 0 &&
      r.left < innerWidth &&
      r.width > 0,
    canStay: last || multipart,
    index: tabbable.indexOf(el),
  };
}

/* ---------------------------------- the runner ---------------------------------- */

async function signIn(page, base, email, lang) {
  await page.goto(`${base}/login?lang=${lang}`, { waitUntil: "networkidle" });
  await page.fill("#email", email);
  await page.fill("#password", "password");
  await Promise.all([
    page.waitForURL((u) => !u.pathname.endsWith("/login"), { timeout: 20000 }),
    page.click("button[type=submit]"),
  ]);
}

async function doRun(browser, base, run) {
  const context = await browser.newContext({
    viewport: { width: run.width, height: run.width < 768 ? 780 : 900 },
    hasTouch: run.width < 768,
    isMobile: false,
    colorScheme: run.theme,
    reducedMotion: "reduce",
  });
  const page = await context.newPage();
  const errors = [];
  page.on("pageerror", (e) => errors.push(String(e.message).slice(0, 120)));
  page.on(
    "console",
    (m) => m.type() === "error" && errors.push(m.text().slice(0, 120)),
  );
  try {
    if (ROLES[run.role]) await signIn(page, base, ROLES[run.role], run.lang);
    else
      await page.goto(`${base}/?lang=${run.lang}`, {
        waitUntil: "networkidle",
      });
    const minSize = run.width < 768 ? 44 : 24;
    for (const p of pagesFor(run.role)) {
      errors.length = 0;
      const res = await page
        .goto(base + p.path, { waitUntil: "networkidle" })
        .catch((e) => ({ status: () => 0, e }));
      const finalPath = new URL(page.url()).pathname;
      if (!res || res.status() >= 400 || finalPath !== p.path) {
        add(
          run,
          p.path,
          "load",
          "not-opened",
          `${res?.status?.()} -> ${finalPath}`,
        );
        continue;
      }
      // Inertia renders after the scripts load: wait for the frame's <main> (a page without one is reported below).
      await page.waitForSelector("main", { timeout: 5000 }).catch(() => {});
      await page.waitForTimeout(150);
      if (SCALE_ONLY) {
        for (const f of await page.evaluate(pageScale))
          add(run, p.path, "scale", f.rule, f.target);
        continue;
      }
      for (const e of errors) add(run, p.path, "console", "error", e);
      for (const f of await page.evaluate(pageStructure, run.lang === "ar"))
        add(run, p.path, "page", f.rule, f.target);
      for (const f of await page.evaluate(pageMotion))
        add(run, p.path, "motion", f.rule, f.target);
      await page.addScriptTag({ content: AXE });
      const axe = await page.evaluate(async (onlyContrast) => {
        const opts = onlyContrast
          ? { runOnly: { type: "rule", values: ["color-contrast"] } }
          : {
              runOnly: {
                type: "tag",
                values: [
                  "wcag2a",
                  "wcag2aa",
                  "wcag21a",
                  "wcag21aa",
                  "wcag22aa",
                  "best-practice",
                ],
              },
            };
        const r = await window.axe.run(document, opts);
        return r.violations.map((v) => ({
          id: v.id,
          impact: v.impact,
          nodes: v.nodes.map((n) => ({
            t: n.target.join(" "),
            s: n.failureSummary?.split("\n")[1]?.slice(0, 140) || "",
          })),
        }));
      }, run.theme === "dark");
      for (const v of axe)
        for (const n of v.nodes) add(run, p.path, "axe", v.id, n.t, n.s);
      if (run.theme === "light" && run.lang !== "fr")
        for (const t of await page.evaluate(pageTargets, minSize))
          add(
            run,
            p.path,
            "targets",
            `min-${minSize}`,
            t.target,
            `${t.w}x${t.h}${t.covered ? " covered" : ""}`,
          );
      if (run.keyboard) {
        const seen = [];
        await page.evaluate(() => document.activeElement?.blur?.());
        for (let i = 0; i < 70; i++) {
          await page.keyboard.press("Tab");
          const f = await page.evaluate(focusState);
          if (!f) break;
          if (!f.shown)
            add(run, p.path, "keyboard", "no-visible-focus", f.target);
          if (!f.onScreen)
            add(run, p.path, "keyboard", "focus-off-screen", f.target);
          const key = `${f.index}:${f.target}`;
          if (
            seen.length >= 2 &&
            seen[seen.length - 1] === key &&
            seen[seen.length - 2] === key
          ) {
            if (!f.canStay) add(run, p.path, "keyboard", "trap", f.target);
            break;
          }
          seen.push(key);
        }
      }
      if (run.scale)
        for (const f of await page.evaluate(pageScale))
          add(run, p.path, "scale", f.rule, f.target);
    }
  } catch (e) {
    add(run, "(run)", "load", "crash", String(e.message).slice(0, 200));
  } finally {
    await context.close();
  }
}

const browser = await chromium.launch({
  channel: process.env.A11Y_BROWSER === "chromium" ? undefined : "chrome",
});
const queue = [...runs];
const started = Date.now();
await Promise.all(
  BASES.map(async (base) => {
    while (queue.length) {
      const run = queue.shift();
      await doRun(browser, base, run);
      console.log(
        `${((Date.now() - started) / 1000).toFixed(0)}s ${run.role} ${run.width} ${run.lang} ${run.theme} done (${queue.length} left)`,
      );
    }
  }),
);
await browser.close();

// Brand colour pairs (own check, light and dark): computed from app.css values.
const hex = (h) =>
  [1, 3, 5]
    .map((i) => parseInt(h.slice(i, i + 2), 16) / 255)
    .map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
const lum = (h) => {
  const [r, g, b] = hex(h);
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};
const ratio = (a, b) => {
  const [x, y] = [lum(a), lum(b)].sort((m, n) => n - m);
  return (x + 0.05) / (y + 0.05);
};
const css = readFileSync(join(ROOT, "backend/resources/css/app.css"), "utf8");
const block = (sel) =>
  Object.fromEntries(
    [
      ...css
        .split(sel + " {")[1]
        .split("}")[0]
        .matchAll(/--([\w-]+):\s*(#[0-9a-f]{6})/gi),
    ].map((m) => [m[1], m[2]]),
  );
const theme = { ...block("@theme"), ...{} };
const light = block(":root");
const dark = block(".dark");
const brand = {
  pitch: theme["color-pitch"],
  sun: theme["color-sun"],
  chalk: theme["color-chalk"],
  alert: theme["color-alert"],
};
const pairs = [];
for (const [name, v] of [
  ["light", light],
  ["dark", dark],
]) {
  pairs.push([name, "ink on page", v["cf-ink"], v["cf-bg"], 4.5]);
  pairs.push([name, "mute on page", v["cf-mute"], v["cf-bg"], 4.5]);
  pairs.push([name, "mute on card", v["cf-mute"], v["cf-card"], 4.5]);
  pairs.push([name, "mute on soft", v["cf-mute"], v["cf-soft"], 4.5]);
  pairs.push([
    name,
    "field border on card (3:1)",
    v["cf-field"] || v["cf-line"],
    v["cf-card"],
    3,
  ]);
  // focus ring: yellow outline with a dark #10201a line inside it (app.css): the better of the two counts
  for (const [where, bg] of [
    ["page", v["cf-bg"]],
    ["card", v["cf-card"]],
    ["soft", v["cf-soft"]],
  ])
    pairs.push([
      name,
      `focus ring on ${where} (3:1, yellow or its dark line)`,
      ratio(brand.sun, bg) >= ratio("#10201a", bg) ? brand.sun : "#10201a",
      bg,
      3,
    ]);
}
pairs.push(["both", "white on pitch", "#ffffff", brand.pitch, 4.5]);
pairs.push(["both", "chalk on pitch", brand.chalk, brand.pitch, 4.5]);
pairs.push(["both", "sun on pitch", brand.sun, brand.pitch, 4.5]);
pairs.push([
  "both",
  "focus ring (yellow) on pitch (3:1)",
  brand.sun,
  brand.pitch,
  3,
]);
pairs.push([
  "light",
  "red text (.text-alert) on page",
  "#b3261e",
  light["cf-bg"],
  4.5,
]);
pairs.push([
  "dark",
  "red text (.text-alert) on card",
  "#ff8a80",
  dark["cf-card"],
  4.5,
]);
pairs.push(["both", "dark text on sun", "#2b2000", brand.sun, 4.5]);
pairs.push(["both", "alert on white", brand.alert, "#ffffff", 4.5]);
const brandRows = pairs.map(([th, what, fg, bg, need]) => ({
  th,
  what,
  fg,
  bg,
  need,
  ratio: fg && bg ? Math.round(ratio(fg, bg) * 100) / 100 : null,
}));

/* ---------------------------------- summary ---------------------------------- */
writeFileSync(
  join(OUT, "results.json"),
  JSON.stringify({ runs, findings, brand: brandRows }, null, 1),
);
const part = (f) => (isPart2(f.path) ? 2 : 1);
const unique = (list) =>
  new Set(
    list.map((f) =>
      [
        f.path,
        f.check,
        f.rule,
        f.target,
        f.width < 768 ? "s" : "l",
        f.theme,
      ].join("|"),
    ),
  ).size;
const lines = [
  "# Accessibility audit",
  "",
  `${new Date().toISOString()} · ${runs.length} runs · ${ALL_PAGES.length} pages`,
  "",
];
lines.push(
  "| Check | Part 1: findings (unique) | Part 2 (stream A pages) |",
  "|---|---|---|",
);
for (const check of [
  "load",
  "console",
  "targets",
  "axe",
  "page",
  "scale",
  "keyboard",
  "motion",
]) {
  const f = findings.filter((x) => x.check === check);
  lines.push(
    `| ${check} | ${unique(f.filter((x) => part(x) === 1))} | ${unique(f.filter((x) => part(x) === 2))} |`,
  );
}
lines.push(
  "",
  "## By rule (part 1, unique)",
  "",
  "| Check | Rule | Count | Pages |",
  "|---|---|---|---|",
);
const byRule = {};
for (const f of findings.filter((x) => part(x) === 1))
  (byRule[f.check + " " + f.rule] ??= []).push(f);
for (const [k, list] of Object.entries(byRule).sort(
  (a, b) => unique(b[1]) - unique(a[1]),
)) {
  lines.push(
    `| ${k.split(" ")[0]} | ${k.split(" ")[1]} | ${unique(list)} | ${[...new Set(list.map((f) => f.path))].slice(0, 12).join(" ")} |`,
  );
}
lines.push(
  "",
  "## Brand colour pairs",
  "",
  "| Theme | Pair | Ratio | Needed |",
  "|---|---|---|---|",
);
for (const b of brandRows)
  lines.push(
    `| ${b.th} | ${b.what} (${b.fg} on ${b.bg}) | ${b.ratio} | ${b.need} ${b.ratio >= b.need ? "ok" : "**fails**"} |`,
  );
writeFileSync(join(OUT, "summary.md"), lines.join("\n") + "\n");
console.log(lines.join("\n"));
