# Accessibility (launch gate: "Accessibility: 44 px targets, contrast, screen-reader labels, font scaling")

Bar: WCAG 2.2 AA plus the spec's 44 px touch targets. The phone app shows the website in its WebView, so the website pass
covers the app's pages too. No visual redesign: the prototype's look stays (larger tap areas are invisible or come from
min-height / padding). Decisions: `decisions.md` 2026-12-30 "Accessibility pass".

## Part 1 (stream B, 2026-12-30)

Pages: the site frame (header, menu, footer, app account bar, dialogs), Home, Opportunities, My space (except My passport
and My career), Network, Football (except Trial days), Data, Plans, Settings, sign-in pages, Notifications, Messages,
Community, /privacy, /account-deletion, every Administration tab except Career checks.

### How to run the audit

`scripts/a11y/audit.mjs` (how to run it is at the top of the file). In short: own `php -S` server(s) on a database COPY
(never the owner's database, never `php artisan serve`), then in PowerShell with dev-shell:

```
$env:PLAYWRIGHT_BROWSERS_PATH='E:\tools\ms-playwright'
node scripts/a11y/audit.mjs --base http://127.0.0.1:8510,http://127.0.0.1:8511 --out <scratch dir> [--quick] [--only /plans,/messages]
```

Playwright and axe-core come from `E:\tools\webkit-check` (not in the project's package.json), with the installed Chrome.
31 runs: guest, test@ (player), club@, admin@, coach@, guardian@ at 360 px and 1280 px in en and ar; dark theme at 360 px
for guest / player / club / admin; fr spot check (guest, player); ar dark at 1280 px. 48 pages: every built page of
`routes/pages.json`, Settings (4 tabs), sign-in / sign-up / forgot password, /app/notifications, /privacy,
/account-deletion and the Administration tabs. A full run takes about 40 minutes with two servers.

Checks: (a) targets: the area that answers a tap (measured with `elementFromPoint`, so labels and invisible hit areas
count) 44 x 44 below 768 px and 24 x 24 above (links inside sentences left out); (b) axe-core (wcag2a/aa, 21a/aa, 22aa,
best-practice) incl. contrast in light and dark, plus the brand colour pairs (text 4.5:1, UI and focus ring 3:1);
(c) page: one h1, html lang / dir, "Skip to content" first, `<main>`, named navs, icons hidden; (d) keyboard: Tab through
the page, a visible focus indicator on every stop, no trap; (e) scale: every font size doubled at 360 px, no sideways
page scroll, no text off screen or cut; (f) motion: with prefers-reduced-motion no endless animation or autoplay video.

### Before / after (unique findings, part 1 pages)

| Check | Before | After |
|---|---|---|
| targets (44 px phone / 24 px desktop) | 724 | 0 |
| axe (names, contrast, landmarks, headings…) | 334 | 0 |
| page (h1, lang / dir, skip link, main) | 15 | 0 |
| scale (200 % text at 360 px) | 25 | 0 |
| keyboard (focus visible, no trap) | 6 | 0 |
| motion | 0 | 0 |
| brand pair: focus ring on light backgrounds | 1.45:1 (fails) | 15.5:1 (dark inner line) |

Before: 2026-12-30 07:31 (stream-b 31f831e). After: 2026-12-30 10:07 full run plus a re-run of the six pages fixed after
it. Results stay in the scratch folder (`b-a11y/before`, `after1`, `after2`), not in git.

### Fixed

- **Touch targets** (`app.css`): every button, `summary`, `[role=button]`, `.hit-area` element and label around a
  checkbox / radio gets an invisible tap area of at least 44 x 44 px on phones (below 768 px or a touch screen) and
  24 x 24 px elsewhere (`::after`, centred, `--cf-hit`); sliders are 44 px tall. Small buttons (`Button size="sm"`) and the
  dialog close button are 44 px on phones; footer, app account bar, legal contact and standalone links (`TextLink`,
  report / message / document links, chips, filter buttons) 44 px tall on phones (`min-h-11`).
- **Contrast**: focus ring = the prototype's 3 px yellow outline plus a dark 2 px line inside it (3:1 on white, the page
  and light green; the yellow carries it on green bands and in dark theme); form field borders `--cf-field` (3.6:1 light,
  3.8:1 dark); red text `.text-alert` / errors #b3261e (6:1) and #ff8a80 in dark theme; dark theme: light mint / yellow
  tints behind light text replaced by the dark soft green or full yellow with dark text; `text-pitch-2` links get
  `dark:text-sun`; Settings appearance tabs and delete warning darker.
- **Screen readers**: field errors (`InputError`) set `aria-invalid` and `aria-describedby` on their field; "Saved." on
  Settings in a `role="status"`; account button named by its sr-only text (no label different from the visible name,
  WCAG 2.5.3); Community "Like" named with its visible count; icons `aria-hidden`; appearance tabs `aria-pressed`;
  Compare players table in a named, focusable scrolling region; card and section headings in order (h2 after the h1).
- **Landmarks and focus**: the green title band (the page's h1) is inside `<main id="main">` (no text outside a landmark,
  "Skip to content" lands on the title); after an Inertia page change the focus goes to `<main>` (`lib/page-focus.ts`)
  so screen readers hear the new page and Tab starts at the top; the mobile menu's Escape gives the focus back to the menu
  button; no positive `tabIndex` on sign-in / sign-up (the order follows the page).
- **Font scaling**: Home's grids, the Opportunities and For clubs filter groups and long links wrap at 200 % text on a 360 px
  screen (no sideways scroll).
- **Motion**: `prefers-reduced-motion: reduce` stops animations, transitions and smooth scrolling.
- Server side: `<html lang dir>` for the 8 languages (already in `app.blade.php`), now covered by `AccessibilityTest`.

### Left (part 1)

- Nothing the audit finds. Not covered by the script and left to the tester's manual pass: a real screen reader
  (TalkBack in the app, NVDA on Windows), Android's own font size setting in the app's WebView, and the wording of the
  labels in the 7 other languages.

## Part 2 (stream A pages)

My passport (/passport), My career (/career), Trial days (/trial-days), Administration › Career checks and the public
player card (/card/…) are stream A's files. The shared fixes above already reach them (frame, footer, buttons' tap areas,
focus ring, landmarks: 85 → 6 target findings, 46 → 21 axe findings, the /career keyboard trap gone). Left for stream A
(found 2026-12-30, after run):

- /passport, 360 px: the "Add" link (34 x 40), "See my career" (32 px tall) and, for coaches, "Shown in Network › Coaches"
  (32 px tall): add `hit-area` (app.css) or `min-h-11`.
- /passport, dark theme: the photo link (`a[href$="#photo"]`) and the link buttons of the media rows use `text-pitch-2`
  without `dark:text-sun` (2.8:1).
- /career, dark theme: the big numbers (`text-pitch`, 34 px and 28 px) are 2.1:1 on the dark card (add `dark:text-sun`);
  the row link buttons (`text-pitch-2 min-h-10`) 2.8:1 and 40 px tall (add `dark:text-sun`, `min-h-11`).
- /career, 200 % text at 360 px: a row's club name ("Académie Sol Béni") and its "Delete" button go off screen (the row
  needs `min-w-0` / `flex-wrap`).
- Before part 1's shared fixes, Trial days' "Programme" buttons were 20 px tall: now 44 px through the buttons' tap area;
  check the look once in the tester's pass.
