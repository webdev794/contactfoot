# Testing log and bugs

For testers (human or Claude's tester agent). After **every** finished task, test:
1. the task itself, and
2. the **linked features** that the new code could affect (see the map below), not only the new screen.

Add bugs to **Open bugs**. When fixed, move them to **Fixed bugs** with the commit and re-test date.

### Testers may fix minor bugs themselves
- **Minor** = small and local: a typo, wrong label or missing translation, a styling issue, a missing or wrong validation message, a one-line logic slip. One or two files, no change to the database structure, the API shape or shared code.
- **Not minor** (log it, don't fix it): anything that changes migrations, routes/API responses, `packages/shared`, access rules/policies, or needs a design decision.
- **Don't overlap with working agents.** Before editing, read the "Agents working now" section at the top of `work_done.md`. If an agent is working on the same feature or files, don't touch them: log the bug and tag that agent's task instead.
- While fixing, add your own line under "Agents working now" (e.g. `[tester] fixing B3 typo on offer card`), and remove it when done.
- After the fix, re-run the test plus its linked features, log the bug under **Fixed bugs** with "fixed by tester". Do not add bug fixes to `tasks_done_today.md` (client list of website features only).

---

## How to write a bug

```
### B<number>. <short title>
- Found: <date> by <name> · Task: <work_done.md item> · Where: web / Android / iPhone / API
- Steps: 1. … 2. … 3. …
- Expected: …
- Actual: …
- Severity: blocker / major / minor
- Screenshot/log: <path or link>
```

---

## Linked features map (what to re-test when something changes)

| If this changes… | …also re-test |
|---|---|
| Sign-in, roles, users table | Every page's access rules, guardian link, admin console, API tokens in the app |
| Player / coach passport | Completeness score, public share card, match score, apply (attached video) |
| Media upload / visibility | Passport, public card (only public media), applications, minors' media never public |
| Offers / offer form | Offers board filters, match score ranking, saved offers, club dashboard, publishing rules (verified club + free-trial declaration + deadline) |
| Applications / status | Club applicant list, player tracker, notifications, under-18 → guardian rule, one application per offer |
| Club verification | Club can't publish before approval, admin queue, audit log |
| Reports / admin actions | Offer hidden when reported for money, audit log, rate limit |
| Translations (fr/en) | Both languages on changed screens, web and app |
| Shared package (`packages/shared`) | Both web and app build and type-check |
| Database migrations | `php artisan migrate:fresh` works; release tar still excludes `.sqlite` and `.env` |
| Anything | Website build (`npm run build`), PHP tests (`php artisan test`), app type-check (`npx tsc --noEmit`) |

---

## Open bugs

### B21. An update tar is made even when nothing for the site changed
- Found: 2026-12-15 by Claude tester agent · Task: Update tars (`deploy/make-release.ps1`, b0d0aab) · Where: deploy script
- Steps: 1. Make a release. 2. Commit a change only in `notes/` (or README, mobile/...). 3. `.\deploy\make-release.ps1`.
- Expected: "Nothing to upload: no site files changed since <commit>" and no tar (only the exact same commit gives that message today).
- Actual: a 1 KB `-update.tar.gz` with 0 site files (only the two RELEASE-*.txt) is made and recorded in last-release.json / history.json. Harmless if uploaded, but the owner may upload an empty tar and run `_deploy` for nothing.
- Severity: minor

### B22. Files that are no longer used are never removed from the server
- Found: 2026-12-15 by Claude tester agent · Task: Update tars (`deploy/make-release.ps1`, b0d0aab) · Where: deploy script
- Steps: 1. Update tar after a frontend change. 2. Update tar after `composer remove laravel/tinker`.
- Expected: needs a decision. The server folder stays the same as a fresh full install.
- Actual: old hashed files in `public/build/assets/` stay on the server after every frontend update (not in RELEASE-DELETE.txt; ~36 files per build); `vendor/bin/psysh` and `vendor/bin/php-parse` stay after their packages are deleted; emptied folders (`vendor/psy/`, `vendor/nikic/`, a folder whose files were all moved) stay. Nothing breaks (the new manifest points only to new files). Fix idea: list `public/build/` as a folder to delete before extracting, or diff the old/new vendor file lists.
- Severity: info

### B29. `/ContactFoot/public` shows a folder listing since the B19 fix
- Found: 2026-12-15 by Claude tester agent · Task: B19 fix (5112d2f, `DirectorySlash Off` in `public/.htaccess`) · Where: web (server .htaccess), XAMPP Apache in `/ContactFoot/`
- Steps: open `http://localhost/ContactFoot/public` (no trailing slash).
- Expected: 404 or 403, as for `/ContactFoot/build`.
- Actual: "Index of /ContactFoot/public" (build/, images/, favicon.ico, index.php, logo.svg, robots.txt; nothing secret). Before the fix it redirected to `/ContactFoot/public/` (Home). Cause: mod_rewrite skips a folder address without a slash, and with `DirectorySlash Off` mod_dir no longer redirects, so mod_autoindex lists it; `Options -Indexes` in both .htaccess files is inside `<IfModule mod_negotiation.c>`, which XAMPP (and maybe the host) does not load. Undoes part of B18 on hosts with listings on.
- Fix idea (checked in the XAMPP copy): in `public/.htaccess` add `<IfModule mod_autoindex.c> Options -Indexes </IfModule>` after the DirectorySlash block → 403; `/ContactFoot`, `/ContactFoot/`, `/build`, pages and assets unchanged. Not fixed by the tester: server config that must also work on LiteSpeed (500 if the host forbids `Options` in .htaccess); check there.
- Severity: minor

### B30. Real folders at the project root redirect to a `/public/` address
- Found: 2026-12-15 by Claude tester agent · Task: B19 re-test · Where: web (root .htaccess), XAMPP Apache in `/ContactFoot/`
- Steps: open `/ContactFoot/vendor` (or `/app`, `/database`, `/resources`, `/storage` before `storage:link`).
- Expected: 404 at the same address (like `/ContactFoot/build` now).
- Actual: 301 → `/ContactFoot/vendor/` → 301 → `/ContactFoot/public/vendor` (Laravel 404). Nothing leaks. Same symptom as B19 but for folders next to `public/` (root `.htaccess`, not changed by 5112d2f).
- Severity: cosmetic

## Fixed bugs

### B46. Training quiz answers are in the website's JavaScript
- Found: 2026-12-16 by Claude tester agent · Task: My space › Training (19b976a) · Where: web (built JS)
- Steps: 1. `npm run build`. 2. Open `public/build/assets/index-*.js` (loaded on every page), or the browser's dev tools on /training.
- Expected: the right answers stay on the server (page props only get the lesson codes, as the commit says).
- Actual: page props are clean, but `packages/shared/src/index.ts` imports the whole `codes/training_lessons.json` for `TRAINING_LESSONS`, so the bundle contains `{code:"football_cv",answer:0},{code:"scouting_video",answer:1},…`. Anyone can read all six answers and get the badge without reading the lessons. Low stakes (self-quiz, badge only), but it breaks the stated rule. Fix idea: keep the answers out of `packages/shared/src` (e.g. a PHP-only file such as `backend/config/training.php`, or `training_lessons.json` without answers plus a server-only answers list), or drop the JSON import from index.ts (the page already gets the codes from the server). Not fixed by the tester (`packages/shared`).
- Severity: minor
- Fixed: 2026-12-16 by developer agent M (Scholarships task): `training_lessons.json` now lists only the lesson codes; the right answers are in the server-only `backend/config/training.php` (used by `TrainingController::answer`). `npm run build` → no `answer` in `public/build/assets/*.js`. Test added in `TrainingTest` (no answers in the shared JSON, one valid answer per lesson). Also: Home step "Training: x/6 lessons" now uses the menu's word in es, ru, ar (and pt, de, zh, which differed too). Re-test pending (tester).

### B45. Home tells a player outside every offer's age range to complete the passport
- Found: 2026-12-16 by Claude tester agent · Task: Age range on offers and trials (Q16, e25f192) · Where: web (Home)
- Steps: 1. Sign in as ward@ (15; every demo offer starts at 16). 2. Open Home.
- Expected: needs a decision: e.g. "No open offer matches your age right now" and a "Take a virtual trial" step, since no offer accepts the player.
- Actual: "No recommended offers yet. Complete your passport to receive offers that match your profile." and the next step "Send your first application", though every offer refuses ward@ (age). Completing the passport would not change it. Texts in `packages/shared`, so not fixed by the tester.
- Severity: cosmetic
- Screenshot/log: C:\Users\Caresort\AppData\Local\Temp\claude\s\808420611574\scratchpad\age\shots\t3-ward-home-en-desk.png
- Fixed: 2026-12-16 by developer agent L (Training task): Home sends `recommendedEmpty` = `passport` (passport missing or under 100 %, old hint kept) or `no_match` ("No open offer matches your age or profile right now…" with links to Virtual trials (players) and Opportunities), 8 languages. Not changed: the "Send your first application" next step still shows for a player no offer accepts. Re-test pending (tester).
- Re-tested 2026-12-16 by Claude tester agent: ward@ with an incomplete passport (50 %) → old passport hint; ward@ made 100 % in a db copy → "No open offer matches your age or profile right now…" with Virtual trials / Opportunities links (8 languages, desk + phone, rtl, also under /ContactFoot/); guest → sign-in text; other roles no reason. **Follow-up fixed by tester:** `HomeController::nextSteps()` shows "Send your first application" only when at least one open offer for the user's role accepts their age (ward@ no longer gets it; coach@, minor@, guardian@ (no DOB) still do); test added in `TrainingTest`.

### B44. Demo login ward@ (15) is documented as "can apply", but no demo offer or trial fits age 15
- Found: 2026-12-16 by Claude tester agent · Task: Age range on offers and trials (Q16, e25f192) · Where: demo data (DemoSeeder), README, tasks_done_today.md
- Steps: 1. `migrate:fresh --seed`. 2. Sign in as ward@ (15, with guardian). 3. Try any offer or virtual trial.
- Expected: ward@ can try the under-18-with-guardian flow, as the logins tables say.
- Actual: every demo offer starts at 16 and the Académie Horizon trial was 16–19, so everything says "This offer/trial is for players aged …".
- Severity: minor
- **Fixed by tester (2026-12-16):** `DemoSeeder::virtualTrials()` creates the Académie Horizon trial with ages 15–19 (still added once only: skipped when any trial exists); README logins and tasks_done_today "How to test" ward@ lines now say ward@ can send the Académie Horizon virtual trial (demo offers start at 16); `AgeRangeTest` demo-data test updated. Checked on a fresh `migrate:fresh --seed` copy: Horizon 15–19, 3 trials / 3 sent / 12 drill videos / 18 media, a 2nd `db:seed` adds nothing; ward@ sees "Ages 15–19" with no note, every offer refused for age.

### B43. Closing the "too many actions" / "too big" notice also closed the open dialog
- Found: 2026-12-16 by Claude tester agent · Task: B38/B39 fix (b79c289, `request-notice.tsx`) · Where: web
- Steps: 1. Use up a limit (e.g. 20 applies in a minute). 2. Opportunities › Apply, type a message, Send → the notice shows above the dialog. 3. Click the notice's X.
- Expected: only the notice closes; the dialog and what was typed stay, so the user can send again after a minute.
- Actual: the Apply (or Report) dialog closed too and the typed message was lost (Radix closes a dialog on a click outside it).
- Severity: minor
- **Fixed by tester (2026-12-16):** `request-notice.tsx` stops the pointerdown on the notice from reaching the dialog. Re-tested en/fr/ar desk + phone and under Apache at /ContactFoot/: X closes the notice, dialog and text stay; Esc / Cancel still close the dialog.

### B39. "Send the trial" (and other actions) refused with a raw 429 page after about 10 clicks in a minute
- Found: 2026-12-16 by Claude tester agent · Task: My space › Virtual trials (706d954) · Where: web / backend (routes/web.php, all `throttle:N,1` routes)
- Steps: 1. chinedu.okafor@ opens the Lakeshore United trial. 2. Within one minute, choose a video for the 4 drills and change a few of them (12 drill actions). 3. Click "Send the trial to Lakeshore United".
- Expected: the trial is sent (send allows 10 per minute, and this is the first send).
- Actual: grey "429 TOO MANY REQUESTS" modal over the page, trial stays a draft; works again after a minute. Cause: Laravel's plain `throttle:N,1` keys the counter by user only, not by route, so **every** throttled route of the site shares one counter per user: the 12 attach/change requests count against send's limit of 10. Same for clubs: after 10 decision changes, "Publish the trial" (10/min) gets 429 (seen in the direct-request test); also Video studio upload (10), passport, career, apply share it. Fix idea: give each limit its own key (third parameter, e.g. `throttle:10,1,trial-send`, or named limiters in `AppServiceProvider`), and show a translated message for 429 instead of the raw page. Not fixed by the tester (routes).
- Severity: major (core flow blocked for a minute with an untranslated error page)
- Screenshot/log: C:\Users\Caresort\AppData\Local\Temp\claude\s\808420611574\scratchpad\tr\shots\r6-b39-send-429.png
- **Fixed (2026-12-16, agent J):** named limiters in `AppServiceProvider::defineFeatureLimiters()`, each with its own counter per user (IP for guests) and a per-minute + per-hour limit: passport 60/600, career 60/600, video-upload 20/120, media-edit 60/600, offers-actions (save) 60/600, offers-apply 20/100, reports 10/30 (offer report was not throttled before), trials-edit (post/attach/remove/send/close) 120/1200, trials-review 120/1200, account-export 10/30. No plain `throttle:N,1` left in `routes/web.php`. A 429 inside the site shows the translated `errors.too_many_requests` notice instead of the raw modal (same mechanism as B38). Checked in Edge on a db copy (:8097): 61 saves → 429, clicking Save shows the notice (en desk, ar phone), passport not affected. Tests in `RateLimitTest`.

### B38. An upload bigger than PHP's post_max_size gets a raw "413 Content Too Large" page
- Found: 2026-12-15 by Claude tester agent · Task: My space › Video studio (77e4295) · Where: web / backend (all forms; PHP limit)
- Steps: 1. Signed in as a player, send `POST /video-studio` with a 45 MB file (PHP limits 40M), by hand or from a page opened before the host lowered its limit.
- Expected: back to the page with the translated "video_studio.errors.too_big" message (or a site-styled error page).
- Actual: Laravel's `PostTooLargeException` → 413. With `APP_DEBUG=false` (checked under XAMPP Apache in `/ContactFoot/`) the plain English Symfony page "Oops! An Error Occurred · The server returned a 413 Content Too Large"; inside the page (Inertia request) it opens as a modal over the studio. The page itself never sends such a file (client size check, and B37 fixed the edge case), so only hand-made or stale-page requests hit it. Locally XAMPP's `display_errors=On` also prints a PHP "POST Content-Length … exceeds the limit" warning above it (not on a host with display_errors off). Fix idea: render `PostTooLargeException` in `bootstrap/app.php` as `back()->withErrors(['video' => 'video_studio.errors.too_big'])` (app-wide exception handling, so not changed by the tester).
- Severity: minor
- Screenshot/log: C:\Users\Caresort\AppData\Local\Temp\claude\s\808420611574\scratchpad\vt\shots\v6-413-prod.png, C:\Users\Caresort\AppData\Local\Temp\claude\s\808420611574\scratchpad\vt\shots\v3-413.png
- **Fixed (2026-12-16, agent J):** `bootstrap/app.php` answers an Inertia request refused with `PostTooLargeException` by a short 413 body with the key `errors.too_big`; the new `RequestNotice` (in the site layout) shows the translated message (8 languages) and keeps the page, no modal. Plain requests get a site 413 page (`resources/views/errors/413.blade.php`) instead of Symfony's. Tests in `RateLimitTest`.

### B41. Every change of the club's decision sends a new bell to the player and the guardian
- Found: 2026-12-16 by Claude tester agent · Task: Virtual trials (706d954) · Where: backend (`VirtualTrialSubmission::review`)
- Steps: club@ sets a trial to Shortlisted, then Not selected, then Shortlisted again (e.g. a mis-click in the select).
- Expected: needs a decision (e.g. only the first decision, or no bell for a change within a few minutes, or "decision changed" wording).
- Actual: 3 bells ("shortlisted", "not selected", "shortlisted") to the player and, for a minor, to each consented guardian. The select changes at once, with no confirm.
- Severity: minor
- **Fixed (2026-12-16, agent J):** `VirtualTrialSubmission::notifyDecision()`: no bell for seen; no bell when the decision is the same as the last one sent (e.g. shortlisted → seen → shortlisted); a change (shortlisted ↔ declined) sends one bell and deletes the still-unread bell of the old decision, so a quick mis-click leaves one bell; a read bell is kept and the change adds one. The bell data now has `submission_id` (bells sent before the fix lack it, so the first repeat after deploy may still send one bell). Test in `VirtualTrialsTest`.

### B42. Video studio delete text does not mention virtual trials
- Found: 2026-12-16 by Claude tester agent · Task: Virtual trials (706d954) · Where: web (all languages)
- Steps: test@ deletes, in Video studio, a video used in a sent virtual trial.
- Expected: the confirm says it is also removed from the trials it was sent with.
- Actual: "Delete this video? It will be removed from your passport and from the applications it was attached to." The club then sees "video deleted" on those drills. Text change in 8 languages (`packages/shared`), so not fixed by the tester.
- Severity: cosmetic
- **Fixed (2026-12-16, agent J):** `video_studio.videos.confirm_delete` now says "…removed from your passport and from the applications and virtual trials it was sent with." (8 languages, spec 42; same text on My passport).

### B40. A video deleted after sending a trial left an empty drill on the player's trial
- Found: 2026-12-16 by Claude tester agent · Task: Virtual trials (706d954) · Where: web
- Steps: 1. test@ sends the FC Rivière-Nord trial. 2. Deletes one of its videos in Video studio. 3. Opens the trial.
- Expected: like the club's view, the drill says the video was deleted.
- Actual: the drill looked never filled (number, no "Video sent", no note) under "Sent to FC Rivière-Nord…"; the club saw "(video deleted)".
- Severity: minor
- **Fixed by tester (2026-12-16):** `virtual-trials/index.tsx` `DrillRow`: a sent trial's drill without a video shows "video deleted" (existing key `virtual_trials.club.deleted`, generic wording in all 8 languages). Re-tested en desk, ar and fr phone: 3 drills show it, the drill still sent shows "Video sent", draft trials unchanged, no overflow.


### B37. A video just under the size shown on the page made the page show a raw 413 error
- Found: 2026-12-15 by Claude tester agent · Task: My space › Video studio (77e4295) · Where: web
- Steps: 1. PHP `upload_max_filesize` = `post_max_size` = 40M (XAMPP; same pattern on most hosts). 2. Video studio, choose a 40 MB − 200 bytes video ("up to 40 MB" on the page). 3. Upload video.
- Expected: either accepted or "The file is too big" before sending.
- Actual: the client check let it through (limit = min(upload_max_filesize, post_max_size)), but the whole request (file + title/category/visibility + multipart boundaries) was over post_max_size, so PHP dropped it and Laravel's 413 page opened as a modal over the studio (B38).
- Severity: minor
- Screenshot/log: C:\Users\Caresort\AppData\Local\Temp\claude\s\808420611574\scratchpad\vt\shots\v3b-near40.png
- **Fixed by tester (2026-12-15):** `VideoStorage::phpUploadLimit()` keeps 64 KB of `post_max_size` for the other form fields (test line added in `VideoStudioTest`). Re-tested: the 40 MB − 200 B file → "too big" and Upload disabled; a file of exactly the new limit (40 MB − 64 KB) uploads and is stored. The page now says "up to 39 MB" with PHP's 40M (whole MB rounded down).


### B35. Opportunities "Next: Career entry" link went to My passport, not My career
- Found: 2026-12-15 by Claude tester agent · Task: My career (1d3de99) · Where: web
- Steps: 1. test@ with bio filled deletes all career entries (next missing item = career entry). 2. Opportunities › player card "Next: Career entry".
- Expected: goes to /career (like the passport page's "Add" link for that item).
- Actual: went to /passport, where the user had to click "Add" again.
- Severity: minor
- **Fixed by tester (2026-12-15):** `side-panels.tsx`: the link is `pagePath('career')` when the next item is `career_entry`. Checked at the root and under `/ContactFoot/`.

### B36. My career form: stat boxes not in line when a label wraps (Arabic, phone)
- Found: 2026-12-15 by Claude tester agent · Task: My career (1d3de99) · Where: web (390 px, ar)
- Steps: /career in Arabic on a phone.
- Expected: Matches / Goals / Assists inputs on one line. Actual: "التمريرات الحاسمة" wraps to 2 lines and pushes the Assists box down.
- Severity: cosmetic
- **Fixed by tester (2026-12-15):** `career/index.tsx`: `mt-auto` on the stat inputs; ar/de/fr at 390 px now in line.

### B33. An adult who types a minor's date of birth is then locked as a minor
- Found: 2026-12-15 by Claude tester agent · Task: My passport (40e5a3d) · Where: web / backend (PassportController)
- Steps: 1. test@example.com (21) opens My passport › Edit. 2. Types a wrong year that makes them 16 (e.g. 2010 instead of 2000), Save. 3. Tries to correct it back to 2005.
- Expected: needs a decision (e.g. confirm before saving an under-18 date, or let support/admin correct it from the admin console).
- Actual: the save is accepted, then every later change to an adult date is refused with "passport.errors.minor_locked"; the user's public media were switched to "verified clubs" (correct for a minor) and stay so. Nothing in the UI warns before saving. No admin screen exists yet to fix it.
- Severity: minor
- Fixed: 2026-12-15 by agent G (My career commit). Decision: server rule unchanged; the Edit popup now shows a confirm step before saving a date of birth that makes an adult (or an account without a date) under 18: it can't be changed afterwards except by Contactfoot support, and public videos/photos become visible to verified clubs only. Admin correction screen stays a pending task in work_done.md. **Re-tested 2026-12-15 by tester: OK** (fr/en/ar, desk + phone, root and /ContactFoot/): adult date saves with no confirm; under-18 date shows the box (age 16, on screen), "Change the date" goes back unsaved, changing the date hides the box, "The date is correct, save" saves; already-minor account gets no confirm and the adult date is still refused (minor_locked); new player and new coach get the confirm on a first under-18 date.

### B34. `?edit=1` stays in the address after the popup is closed or saved
- Found: 2026-12-15 by Claude tester agent · Task: My passport (40e5a3d) · Where: web
- Steps: 1. Home › "Complete your passport" (or Opportunities "Next: …", or the Apply "date of birth" link). 2. Save or close the popup. 3. Reload the page (or Back/Forward).
- Expected: the page without the popup.
- Actual: the address is still `/passport?edit=1`, so a reload opens the Edit popup again. Fix idea: replace the URL without `edit` when the popup closes (`router.replace` / `history.replaceState`).
- Severity: cosmetic
- Fixed: 2026-12-15 by agent G (My career commit): closing or saving the popup removes `edit` from the address (Inertia replace = history.replaceState, browser's own path so the /ContactFoot base stays); reload does not reopen it. **Re-tested 2026-12-15 by tester: OK** (root and /ContactFoot/): from Home "Complete your passport" and Opportunities "Next:", Cancel / Esc / Save → address `/passport`, reload keeps it closed, Back → Home / Opportunities, Forward → `/passport` without the popup.

### B31. Second nationality could be saved equal to the country of origin
- Found: 2026-12-15 by Claude tester agent · Task: My passport (40e5a3d) · Where: backend (`PATCH passport/countries`)
- Steps: 1. test@example.com (origin CI). 2. Direct request `PATCH /passport/countries` with only `second_nationality=CI` (or only `origin_country` = the stored second nationality).
- Expected: refused with "passport.errors.same_country", as when both lists are sent (the page always sends both).
- Actual: saved (origin CI, second nationality CI): `different:origin_country` only compares with a value in the same request.
- Severity: minor
- **Fixed by tester (2026-12-15):** `PassportController::updateCountries()` also compares with the stored value after `fill()`; test added in `PassportTest` ("refuses the same country twice").

### B32. Apply popup "date of birth required" link did not open the Edit popup
- Found: 2026-12-15 by Claude tester agent · Task: My passport (40e5a3d), Opportunities Apply popup · Where: web
- Steps: 1. A player without a date of birth clicks Apply. 2. "Go to my passport".
- Expected: like the Home "Add your date of birth" step, the Edit popup opens on the date of birth.
- Actual: went to `/passport` without the popup (the user had to find "Edit").
- Severity: minor
- **Fixed by tester (2026-12-15):** `offer-dialogs.tsx`: the link is `passport?edit=1` for `date_of_birth_required` (guardian_required still goes to the passport page, where the guardian note is). Checked at the root and under `/ContactFoot/`.


### B19. Folder address without a slash shows "public" in the address bar
- Found: 2026-12-14 by Claude tester agent · Task: Subfolder deploy · Where: web (server .htaccess)
- Steps: open `/ContactFoot/build` (no trailing slash).
- Expected: 404 at the same address. Actual: redirected to `/ContactFoot/public/build/` which shows 404. Nothing leaks.
- Severity: cosmetic

**Fix (2026-12-15, agent E):** `DirectorySlash Off` in `public/.htaccess`, so Apache no longer adds the slash itself (that redirect used the inner `public/` path); folders go to Laravel's 404 at the same address. Checked with XAMPP Apache in a `/ContactFoot/` folder: `/ContactFoot/build` and `/build/assets` → front controller (404), `/ContactFoot` still → `/ContactFoot/`, assets 200. LiteSpeed on the test server: re-check `/ContactFoot/build` after the next tar.

### B20. Successful `_deploy` runs are not in the log on the test server
- Found: 2026-12-14 by Claude tester agent · Task: Subfolder deploy · Where: backend (DeployController)
- Actual: success is logged as `notice` but `env.testserver.example` sets `LOG_LEVEL=warning`. Wrong-token attempts are logged.
- Severity: info. Fix next release (log success as warning or info and lower the level).

**Fix (2026-12-15, agent E):** success is logged with `Log::warning('Deploy page run')` (the live `.env` is never shipped, so lowering LOG_LEVEL there would not reach the server). Test in `SubfolderDeployTest`.

### B24. No bell notification when an application is sent
- Found: 2026-12-15 by Claude tester agent · Task: Opportunities page (7ee0fac) · Where: web
- Steps: 1. test@example.com applies to the FC Rivière-Nord offer. 2. Sign in as club@example.com, open the bell.
- Expected (tester brief): the club (and/or the player) gets a bell notification.
- Actual: no notification row is written (nothing in the app sends notifications yet; the bell only shows seeded ones). Home counters do go up (4 → 5 received, 1 → 2 new). Belongs to the open task "Notifications: in-app list, push, email".
- Severity: minor (feature not built yet)

**Fix (2026-12-15, agent E):** `Application::submit()` sends `App\Notifications\ApplicationReceived` (database only, no queue) to every member of the offer's club: "New application for {club}" in 8 languages; the bell links to `opportunities?offer=<id>` (link built when read, so base-aware). No applicant data in it. Player-side notifications (status changes) stay in the Notifications task.

### B25. Home "Recommended for you" still lists offers the player already applied to
- Found: 2026-12-15 by Claude tester agent · Task: Home real numbers (7ee0fac) · Where: web
- Steps: 1. test@example.com applies to FC Rivière-Nord and Atlas Union FC. 2. Open Home.
- Expected: needs a decision; probably recommend offers not yet applied to.
- Actual: both stay in the top 3 at 100 % (`OfferBoard::recommended()` does not skip applied offers).
- Severity: minor

**Fix (2026-12-15, agent E):** `OfferBoard::recommended()` leaves out offers the user applied to.

### B26. Small wording/order points on Opportunities
- Found: 2026-12-15 by Claude tester agent · Task: Opportunities page (7ee0fac) · Where: web
- 1. French Apply popup title "Candidater: Milieu offensif": French needs a space before ":" ("Candidater : …", as in apply_popup.png "Apply : …"); the colon is hard-coded in `offer-dialogs.tsx`, so a fix needs a translated template key (8 languages).
- 2. Continent filter order is Oceania, Europe, South America, Africa, Middle East, North America (code-list order); Africa first or alphabetical would read better.
- Severity: cosmetic
- Screenshot/log: C:\Users\Caresort\AppData\Local\Temp\claude\s\808420611574\scratchpad\ui\shots\phone-L-fr-apply.png

**Fix (2026-12-15, agent E):** 1. new key `opportunities.apply_dialog.title_for` in 8 languages (fr "Candidater : …" with a non-breaking space). 2. continents in code-list order (Africa, Europe, Middle East, Asia, North America, South America, Oceania; only those on the board).

### B27. "My applications" link does nothing when the offer is not on the current list
- Found: 2026-12-15 by Claude tester agent · Task: Opportunities page (7ee0fac) · Where: web
- Steps: 1. Apply to an offer. 2. Filter the board so the offer is hidden (or the offer closes / is hidden / its club loses verification, or it is past the first 20 cards). 3. Click the application's title in "My applications".
- Expected: goes to the offer (e.g. clears filters, or opens the offer read-only, see B9).
- Actual: the link is `#offer-<id>` on the same page; with no such card nothing happens.
- Severity: minor

**Fix (2026-12-15, agent E):** links from My applications, Home and the bell use `opportunities?offer=<id>` (Ziggy `route()`): the page scrolls to and highlights the card; when it is not in the list (filters, show more) its card is shown on top under "The offer you opened"; closed/hidden offers are shown read-only (no Save/Apply/Report) to people `OfferPolicy::view` allows (applicant, guardian, club, admin); unknown or not allowed → "This offer is no longer available."

### B28. Home for agents, scouts, admins shows player counters
- Found: 2026-12-15 by Claude tester agent · Task: Home real numbers (7ee0fac) · Where: web
- Steps: sign in as agent@example.com or admin@example.com, open Home.
- Actual: "0 applications, 0 saved offers, 0 % passport complete" and "Complete your passport to receive offers…" (they have no passport). Their modules come later (comment in HomeController).
- Also (2026-12-15 re-test): same for new photographer and sponsor accounts; new club/academy accounts get the right club counters but "Recommended for you" still says "Complete your passport to receive offers…" (clubs have no passport).
- Severity: info

**Re-test (2026-12-15, Claude tester agent):** B19, B20, B24–B28 pass (see Test runs). B19 side effect logged as B29.

**Fix (2026-12-15, agent E):** Home per account type (prop `mode`): players/coaches/guests unchanged; clubs/academies: club counters + "Your open offers" with application counts (no passport text); admins: clubs to verify, open reports, open offers, new today + steps to verify clubs/check reports; agents, scouts, photographers, sponsors: open offers, new today, saved offers, unread messages + "Latest offers" (no match %) + one step (browse offers / Photographers / Sponsors page). No placeholder numbers.

### B23. French "Striker" label was feminine ("Attaquante")
- Found: 2026-12-15 by Claude tester agent · Task: Opportunities page (7ee0fac), i18n spec 30-opportunities.json · Where: web (fr)
- Steps: open /opportunities or Home in French.
- Expected: "Attaquant" (men's and general offers, player position, filter). Actual: "Attaquante" everywhere (the prototype lookup picked the women's-offer translation).
- Severity: minor
- **Fixed by tester (2026-12-15):** spec entry `{ "en": "Striker", "fr": "Attaquant" }`, locales rebuilt (only fr.json changed).

### B1. App type-check fails on a fresh checkout until `npx expo start` has run once
- Found: 2026-12-11 by Claude tester agent · Task: Project setup (Expo app) · Where: app (dev tooling)
- Steps: 1. Fresh clone (or no `mobile/expo-env.d.ts`). 2. `cd mobile; npx tsc --noEmit`.
- Expected: type-check passes.
- Actual: `src/components/animated-icon.web.tsx(5,21): error TS2307: Cannot find module './animated-icon.module.css' or its corresponding type declarations.` and `src/constants/theme.ts(6,8): error TS2882: Cannot find module or type declarations for side-effect import of '@/global.css'.` Cause: `expo-env.d.ts` (`/// <reference types="expo/types" />`) is git-ignored and only generated by `expo start`. Tester created it locally (same content Expo generates); tsc then passes. Fix idea: mention in README / test steps, or add a `typecheck` script that works without it.
- Severity: minor
- Screenshot/log: above

### B2. README "One-time setup" doesn't say to load `dev-shell.ps1` first
- Found: 2026-12-11 by Claude tester agent · Task: README rewrite · Where: docs
- Steps: 1. Follow README section 2 "One-time setup" top to bottom in a new terminal.
- Expected: commands run with PHP 8.4 / Node 24.
- Actual: the `. .\dev-shell.ps1` step is only under "Every time", which comes after the setup block, so on this PC `composer install` / `npm install` would use the old PHP 8.2 / Node 16 from C:/D:. Fix idea: start the setup block with `cd <project>; . .\dev-shell.ps1`, or move "Every time" above it.
- Severity: minor
- Screenshot/log: n/a

**Fixes (2026-12-11, Claude):** B1 — committed `mobile/src/types/expo.d.ts` with the Expo types reference; `tsc --noEmit` passes with and without `expo-env.d.ts`. B2 — README one-time setup now starts with `. .\dev-shell.ps1`.

### B3. Apply rules are only checked in `Application::submit()`, not when an application is saved
- Found: 2026-12-14 by Claude tester agent · Task: Data layer (agent B) · Where: API / backend
- Steps: 1. Demo data; minor@example.com (16, no guardian). 2. `Application::create(['user_id' => $minor->id, 'offer_id' => <open player offer>])`.
- Expected: refused (guardian_required), like `Application::submit()` and `Gate::inspect('create', ...)` do. The offer publishing rule is enforced on every save "so no code path can skip it"; the under-18 rule should be equally hard.
- Actual: the application is created. Same for no date of birth, suspended user, coach → player offer, closed offer. Only "one per offer" is safe (DB unique). Fix idea: run `applyBlockReason()` in a `creating` hook (and keep `submit()` as the friendly entry point).
- Severity: major (child-safety rule depends on every future controller calling `submit()`)
- Screenshot/log: tester script, "FAIL minor via Application::create refused -- BYPASS: created"

### B4. Mass updates through the query builder skip the publishing rule and code validation
- Found: 2026-12-14 by Claude tester agent · Task: Data layer (agent B) · Where: backend
- Steps: 1. Draft offer of the pending club Étoile de Kribi. 2. `Offer::query()->whereKey($id)->update(['status' => 'published'])`. 3. `Offer::query()->whereKey(1)->update(['country' => 'XX'])`.
- Expected: refused.
- Actual: both are written (no model events on builder updates; `DB::table()` too). Normal Laravel behaviour, but it is the one path around "an offer cannot be published unless...". `$offer->update(['status' => ...])` is safe (status is not fillable, silently ignored); `status =` / `forceFill` / `publish()` are all refused correctly. Fix idea: note in the model and in the developer notes "never mass-update offers.status/codes", or override the Offer builder's `update()` to refuse `status`.
- Severity: minor
- Screenshot/log: "FAIL Offer::query()->update bypass blocked -- status after query update=published"

### B5. Offer role, type and position are not checked against each other
- Found: 2026-12-14 by Claude tester agent · Task: Data layer (agent B) · Where: backend
- Steps: 1. Create an offer with `role = coach`, `type = trial`. 2. Create a player offer with `position = goalkeeping_coach` (a coach speciality).
- Expected: refused (coach offers are `coaching_job`, player offers use player positions; `Codes::positionsFor()` exists for this).
- Actual: both saved. A coach offer of type trial then scores 0 % for every user (match score requires coaching_job ⇔ coach). Same for coach speciality: `CoachProfile.speciality` accepts player positions.
- Severity: minor
- Screenshot/log: "FAIL coach offer type trial refused? -- accepted"

### B6. Some admin actions on the models don't check that the user is an admin
- Found: 2026-12-14 by Claude tester agent · Task: Data layer (agent B) · Where: backend
- Steps: 1. `$offer->remove($player)`, `$offer->hide($player)`, `$coachProfile->markLicenceChecked($player)` with a normal player.
- Expected: refused, like `Club::verify()`, `Report::resolve()` and `ClubDocument::decide()` (they throw AuthorizationException).
- Actual: done, and audit_log records the player as actor of `offer.removed` / `coach.licence_checked`. The policies (`OfferPolicy::moderate`, `CoachProfilePolicy::checkLicence`) do deny non-admins, so it is only a risk if a controller forgets the policy. (`hide(null)` from the report rule must stay allowed.)
- Severity: minor
- Screenshot/log: "FAIL non-admin offer->remove() refused"

### B7. A minor's media row can still say `public` in the database
- Found: 2026-12-14 by Claude tester agent · Task: Data layer (agent B) · Where: backend
- Steps: 1. Adult player with a public photo. 2. `PlayerProfile::whereKey($id)->update(['date_of_birth' => <15 years ago>])` (or change a coach's date of birth via `CoachProfile`, which has no lock hook). 3. Look at `media.visibility`.
- Expected: `verified_clubs`.
- Actual: stays `public`. Saving the profile through Eloquent does lock it (tested), and `Media::isPublic()` / `MediaPolicy::view` re-check the age, so guests are still denied today. But there is no query scope for "public media": a future public list that filters `where('visibility', 'public')` would show a minor's media. Fix idea: add a `Media::scopePubliclyVisible()` that excludes minors, and the same lock in `CoachProfile::saved`.
- Severity: minor
- Screenshot/log: "dob via query update ... db visibility=public"

### B8. An offer whose deadline is today can be published
- Found: 2026-12-14 by Claude tester agent · Task: Data layer (agent B) · Where: backend
- Steps: 1. Verified club, free trial declared, `deadline = today`. 2. `$offer->publish()`.
- Expected (per task brief: "a future deadline"): refused, or confirm that "closes today" counts as open.
- Actual: published (`publishBlockReason()` only refuses `deadline < today`; `scopeOpen` also keeps today). Needs a decision, not necessarily a code change.
- Severity: minor
- Screenshot/log: "deadline today allowed? -- allowed"

**Fixes (2026-12-14, fixed by agent B):** B3 — `Application` `creating` hook runs `applyBlockReason()` on every insert (`create()`, `forceFill()->save()`, factory) and throws `CannotApply`; `submit()` stays the friendly entry point. B4 — `Offer::scopePubliclyVisible()` (published + club verified + free trial + deadline ≥ today; `open()` is an alias), `Offer::isOpen()`/`isPubliclyVisible()` re-check the same, `OfferPolicy::view` uses it; model comment: never mass-update `offers.status`. B5 — offer saving refuses coach ⇔ `coaching_job` mismatches and positions of the wrong role; `CoachProfile.speciality` must be a coach position, `PlayerProfile.position` a player position. B6 — `Offer::hide()`/`remove()` and `CoachProfile::markLicenceChecked()` throw AuthorizationException for non-admins; the report rule uses new `Offer::hideBySystem()` (actor null). B7 — `Media::scopePubliclyVisible()` (owner's age from date of birth, unknown age = not public) and `Media::isPublic()` use the same rule; `CoachProfile` also locks media when its date of birth shows a minor; model comment: never mass-update `media.visibility`. B8 — decision: deadline of today is allowed (closes at end of day); comment in `publishBlockReason()` + test that yesterday is refused. Also: `User` comment that accounts are always deleted through the model (notifications cleanup); `LOCALES` in `packages/shared/src/index.ts` = all 8 languages; `Club::hidePublishedOffers($admin)` for Q11 (not run automatically). Tests: `tests/Feature/Data/DataBugFixesTest.php`; `php artisan test` 119 passed, `npx tsc --noEmit` and `npm run build` pass.

**Re-tested 2026-12-14 by Claude tester agent:** B3–B8 all pass (own script, 81 checks on a scratch SQLite file). New B9 (applicants lose access to a closed offer) is linked to the B4 policy change.

### B9. A player can no longer open an offer they applied to once it closes or is hidden
- Found: 2026-12-14 by Claude tester agent · Task: Data fixes B3–B8 (agent B, `OfferPolicy::view`) · Where: backend (affects player tracker)
- Steps: 1. Demo data; test@example.com has applied to the SK Nordvik offer. 2. Move that offer's deadline to yesterday (or an admin hides it, or the club loses verification). 3. `Gate::forUser($yaya)->allows('view', $offer)`.
- Expected: needs a decision. The player tracker ("My applications") will link to the offer; an applicant probably should still see the offer they applied to (maybe with a "closed" label), as the club's members and admins can.
- Actual: denied. `OfferPolicy::view` now allows only `isPubliclyVisible()` offers, club members and admins. Policy change, so not fixed by the tester.
- Severity: minor
- Screenshot/log: `app/Policies/OfferPolicy.php` `view()`

**Fix (2026-12-14, fixed by agent B):** B9 — owner decision: `OfferPolicy::view` also allows (read-only) users who applied to the offer and consented guardians of a ward who applied, whether the offer is closed, hidden or its club lost verification; nobody else gains access, `update` is unchanged and public lists still use `Offer::publiclyVisible()`. Tests in `tests/Feature/Data/DataRolesAndAccessTest.php`; `php artisan test` 128 passed, `npx tsc --noEmit` and `npm run build` pass.

### B10. Desktop header: menu labels wrap and the language picker is cut off
- Found: 2026-12-14 by Claude tester agent · Task: Website frame + Home (agent A) · Where: web (1280–1366 px)
- Steps: 1. Open `/` at 1280 or 1366 px wide in fr, es, pt, de, ru or ar (or signed in as admin@example.com, first name "Contactfoot").
- Expected: header on one line, all controls visible.
- Actual: "Mon espace", "Моё пространство", "كرة القدم", "Se connecter", "تسجيل الدخول" broke onto two lines (header 88 px) and in ru/fr (1280) and ru (1366, admin) the language picker ran past the right edge of the screen (hidden by `overflow-x-clip`).
- Severity: minor
- Screenshot/log: C:\Users\Caresort\AppData\Local\Temp\claude\s\324927816549\scratchpad\uitest\desk-20-home-ru.png (before), C:\Users\Caresort\AppData\Local\Temp\claude\s\324927816549\scratchpad\uitest\desk-30-admin-ru-1280.png (before)

### B11. Phone: the notification panel is cut off on the left
- Found: 2026-12-14 by Claude tester agent · Task: Website frame + Home (agent A) · Where: web (phone)
- Steps: 1. Sign in at 390×844. 2. Tap the bell.
- Expected: the panel fits the screen.
- Actual: the 358 px panel was anchored to the bell (not the screen edge), so its first ~40 px (start of every notification text) were off screen.
- Severity: major
- Screenshot/log: C:\Users\Caresort\AppData\Local\Temp\claude\s\324927816549\scratchpad\uitest\phone-09-bell-open.png (after fix)

### B12. Phone: the menu (hamburger) button is off screen on narrow phones
- Found: 2026-12-14 by Claude tester agent · Task: Website frame + Home (agent A) · Where: web (phone)
- Steps: 1. Open `/` as a guest at 360 px wide (any language except zh), or 390 px in fr or de.
- Expected: logo, sign-in, bell and menu button all visible.
- Actual: the logo could not shrink (`shrink-0`, 181 px), so the menu button (or bell) was pushed past the screen edge: the whole menu was unreachable.
- Severity: major
- Screenshot/log: measured with Playwright (button right edge > viewport)

### B13. `<html lang/dir>` not updated when the language changes without a page load
- Found: 2026-12-14 by Claude tester agent · Task: Website frame + Home (agent A) · Where: web
- Steps: 1. Browse as a guest in English (or Arabic). 2. Sign in through the dialog as a user whose saved language is French (or Arabic).
- Expected: `<html lang>` and `dir` follow the new language (rtl for Arabic, ltr otherwise).
- Actual: text switched to the account's language but `<html>` kept the old `lang`/`dir`, so an Arabic page could stay left-to-right (or a French page right-to-left) until a reload.
- Severity: minor
- Screenshot/log: `html lang=en` with French text after sign-in

**Fixes (2026-12-14, fixed by tester):** B10 — `site-header.tsx`: nav links `whitespace-nowrap` and tighter padding/gap between 1280 and 1535 px (`xl:px-2.5 2xl:px-3.5`, `gap-0.5 2xl:gap-1`), logo 32 px high in that range; `menu-group.tsx`: same for the dropdown buttons; `account-menu.tsx`: header buttons don't wrap from 1280 px, and the signed-in button shows only the initials between 1280 and 1535 px (name again from 1536 px, truncated). B11 — `notification-bell.tsx`: below 640 px the panel is fixed to the screen (16 px margins), and it scrolls when taller than the screen. B12 — `site-header.tsx`: below 640 px the logo may shrink. B13 — `lib/i18n.ts` `activateLocale()` sets `document.documentElement.lang` and `dir` (`localeDir`). Re-tested in Edge: 8 languages × 320/360/390/768/1280/1366 px (guest) and 1280/1366 (admin) — nothing off screen, no wrapped desktop labels; bell panel and Arabic sign-in on phone OK; hamburger navigates; `php artisan test`, `npx tsc --noEmit`, `npm run lint`, `npm run build` pass.

### B14. Signing in switches the whole site to the account's saved language
- Found: 2026-12-14 by Claude tester agent · Task: Website frame + Home (agent A) · Where: web
- Steps: 1. As a guest, browse in English (picker or browser language). 2. Sign in through the header dialog as test@example.com (saved language `fr`).
- Expected: needs a decision. Either keep the language the visitor was just using (and save it on the account), or keep the account's language but say so.
- Actual: the page silently switches to French right after signing in (`SetLocale` puts `users.language` before the cookie). Not fixed: needs an owner decision.
- Severity: minor
- Screenshot/log: C:\Users\Caresort\AppData\Local\Temp\claude\s\324927816549\scratchpad\uitest\desk-07b-just-signed-in.png

### B15. Phone header: the "Sign in" button wraps to two lines
- Found: 2026-12-14 by Claude tester agent · Task: Website frame + Home (agent A) · Where: web (phone)
- Steps: 1. Open `/` as a guest at 390×844 (or 360) in en, fr, es, ar or zh.
- Expected: one-line button, header 64 px high like other languages.
- Actual: "Sign in" / "Se connecter" / "تسجيل الدخول" break onto two lines and the header grows to 86 px. Not fixed: forcing one line pushes the menu button off screen (see B12). Fix idea: icon-only account button below `sm`, or a shorter label. Design decision.
- Severity: minor
- Screenshot/log: C:\Users\Caresort\AppData\Local\Temp\claude\s\324927816549\scratchpad\uitest\phone-01b-home-guest-top.png, C:\Users\Caresort\AppData\Local\Temp\claude\s\324927816549\scratchpad\uitest\phone-21-ar-hamburger.png

### B16. `npm run format:check` fails on two files
- Found: 2026-12-14 by Claude tester agent · Task: Website frame + Home (agent A) · Where: web (tooling)
- Steps: 1. `cd backend; npx prettier --check resources/`.
- Expected: no warnings.
- Actual: `resources/css/app.css` and `resources/js/ssr.jsx` need formatting. Not fixed by the tester (`npm run format`, owner's call). Lint, tsc and build pass.
- Severity: minor
- Screenshot/log: prettier output

**Fixes (2026-12-14, fixed by agent A):** B14 — owner decision: the language chosen in this browser wins. `SetLocale` now checks the cookie before `users.language`; on sign-in `SetLocale::rememberBrowserLanguage()` saves the cookie's language on the account (sign-up already saved the language being browsed). With no cookie in the browser, the account's language is used. Tests in `tests/Feature/LocaleTest.php` (B14 cases). B15 — `account-menu.tsx`: below 640 px the guest button is a person icon only (44×44, `aria-label` and `title` = "Sign in" translated, text kept for screen readers); from 640 px the text shows on one line. Measured in Edge for 8 languages at 320/360/390/414/640/768/1024/1280/1366 px: header 64 px, nothing off screen or wrapped (hamburger still visible, so B12 not back). B16 — `prettier --write` on `resources/css/app.css` and `resources/js/ssr.jsx` (formatting only); `npx prettier --check resources/` passes.

**Re-test (2026-12-15, Claude tester agent):** B14 and B15 confirmed fixed in Edge on a copy of the database (see Test runs). Tester fix: the `SetLocale` class comment still described the old order (account before cookie); updated to cookie → account → browser → French.

**Fixes (2026-12-15, fixed by the tester, update-tar test):** `-Since <not a commit>` gave a raw git error ("rev-parse ... failed: fatal: Needed a single revision"); now "-Since 'x' is not a commit in this repository. Give a commit id (see releases/history.json)." RELEASE-README said "RELEASE-DELETE.txt is empty" although it holds comment lines: now "lists no paths". README "First upload" step 1 and the script's FIRST DEPLOY notes now say to upload the **full** tar (`-Full`; with a last-release.json present the default is an update tar) and to delete the two RELEASE-*.txt files.

**Fixes (2026-12-14, fixed by the tester):** B17 — `DeployController`: sending the token as a list (`token[]=x`) gave a 500; now a 403. B18 — `public/.htaccess`: hosts that allow folder listings showed the contents of `/build/`, `/images/`, `/storage/`; any real folder now goes to Laravel (404).

## Test runs

| Date | Task tested | Linked areas re-tested | Result | Tester |
|---|---|---|---|---|
| 2026-12-11 | Project setup | Web build, migrations (SQLite), release tar contents | Pass | Claude |
| 2026-12-11 | README rewrite, `dev-win` composer script, test-user seeder (firstOrCreate, skipped in production), APP_URL | `composer validate`; `migrate:fresh --seed` + re-seed (still 1 user) + `--env=production` seed skips; login test@example.com/password → 302 /dashboard → 200, wrong password → back to /login, /dashboard 302; `php artisan test` (26 passed); `npm run build`; `npx tsc --noEmit` (mobile); release tar (no .env, *.sqlite, LOGINS.private.md, tests); `LOGINS.private.md` git-ignored | Pass with 2 minor bugs (B1 tsc needs generated `expo-env.d.ts`, B2 README setup order) | Claude tester agent |
| 2026-12-14 | Data layer (agent B): migrations, models, policies, Codes/MatchScore, shared code lists, DemoSeeder/factories, Pest, release copies codes | Own scripts on a separate SQLite file (local db untouched): migrate:fresh --seed + re-seed (idempotent); publishing rule (status=, forceFill, create, publish(), later edits, mass update); apply rules (duplicate, minor/guardian incl. unconsented link, no DOB, no profile, suspended, coach↔player, club user, draft, minor coach); visibleTo + ApplicationPolicy; media visibility (guest, other player, verified/pending club, minor forced, DOB changed to minor); account deletion cascade (profile, career, media, applications + history, saved, guardian links, memberships, notifications; audit_log + reports kept with null user); asks_for_money hides offer + audit; admin-only verify/resolve/decide + audit; AuditLog/Club policies; code validation (position, country, type, lowercase, languages array, category, role); match score PHP = TS on 17 fixtures + 3,000 random cases; demo data vs opportunities.png and test accounts; `php artisan test` (108 passed, uses :memory:); `npm run build`; `npx tsc --noEmit`; test@example.com password check (no dev server running, HTTP skipped); release tar has 22 database/codes/*.json, no .env / *.sqlite / LOGINS.private.md / tests; extracted release: codes found in database/codes, migrate --force, production seed skipped, config:cache OK; migrations read for MySQL (no SQLite-only SQL) | Pass with 1 major (B3) and 5 minor (B4–B8) bugs, nothing fixed | Claude tester agent |
| 2026-12-14 | Re-test of data fixes B3–B8 | Own script (81 checks) on a scratch SQLite file; local db and the :8012 server not touched. B3: `create()`, `forceFill()->save()` and the factory are refused for a minor without a guardian, no date of birth, a suspended user, coach→player, a draft offer, a past deadline, an unknown user and a duplicate; `moveTo()` still works after the offer closes. B4: a builder-published draft, no free-trial declaration, no deadline, deadline yesterday and an unverified club are all left out of `open()`, `publiclyVisible()`, `isOpen()` and the guest view; deadline today (also stored with a time) shows; club members still see the draft. B5: coach/trial, player/coach position, player/coaching_job, coach/player position, role `club`, coach speciality and player position all refused, valid ones pass, seeded offer edits work. B6: hide/remove/licence check refused for a player and a club user, allowed for admins with an audit row. B7: scope and `isPublic()` agree for an adult, a minor set by builder, unknown age, no profile, 18 today / tomorrow, and a coach changed to a minor (db row locked). B8: today publishes, yesterday and no deadline refused. Linked: `submit()` for an adult (history row) and a 15-year-old with a consented guardian; refused without a guardian or with an unconsented one; `migrate:fresh --seed` + re-seed (6 applications, 2 for test@, scam offer hidden, 13 open offers, only test@'s media public); asks_for_money hides the offer, audit actor null, by=system; other report types don't hide; club verify/reject audit + `hidePublishedOffers` (admin only, audit); user delete cascade; `LOCALES` (only `@shared/i18n` is imported by the web; the PHP `SetLocale::LOCALES` has the same 8); `php artisan test` 119 passed; backend `npx tsc --noEmit`, `npx eslint .` (run without `--fix`), `npm run build`; mobile `npx tsc --noEmit` | Pass, 1 new minor bug (B9, needs a decision), nothing fixed | Claude tester agent |
| 2026-12-14 | Website frame + Home (agent A) | Visual check in Edge (Playwright, 1366×900 and 390×844): Home guest/signed in, My space dropdown, bell (guest + signed in), AI assistant panel, sign-in / create-account dialogs, wrong password, account dialog, Copy my data (clipboard JSON), erase form, /news coming-soon, Home in ar (rtl), zh, ru, fr — compared with homepage.png and popup screenshots; header fit in 8 languages at 320–1366 px; all 26 menu routes: guest 200 (/admin → /login), player and club 200 (/admin 403), admin 200; /dashboard → /; /login, /register, /forgot-password, /reset-password, /settings/* OK; guest language cookie (de persists on a new page; invalid locale 422); signed-in language saved in users.language; bell 4 → 0 after opening (DB read_at set); register through dialog as club with phone (role, phone, language saved); POST /register role=admin → 422; export has only the signed-in user (no password/remember_token, no other users); erase: wrong password refused, right password deletes and signs out, export then → /login; `php artisan test` (128 passed), `npm run build`, `npx tsc --noEmit`, `npm run lint`; release tar has routes/pages.json, public/images/*, 22 database/codes/*.json, no .env / *.sqlite / LOGINS.private.md / tests / public/hot | Pass after fixes: 2 major (B11, B12) + 2 minor (B10, B13) fixed by tester; 3 minor open (B14 language after sign-in — decision, B15 phone Sign in wraps, B16 prettier) | Claude tester agent |
| 2026-12-14 | Subfolder deploy (agent E) + temporary Opportunities "Coming soon" + first test-server tar | Security review of `_deploy` (hash_equals, 404 without token, 403 wrong token, rate limit 429, no seed in production, token not in output/log), .htaccess blocks (.env, sqlite + wal, composer, artisan, .git, logs, vendor, routes); `php artisan test` 146 passed, backend + mobile tsc, eslint, build; no hard-coded root URLs left; root install on :8010 in Edge (26 links, dropdown, logo, Coming soon, language, sign in, bell, account, settings, sign out, /dashboard); real release extracted under XAMPP Apache at /ContactFoot/ — same checks, every request and cookie stays in the folder, `_deploy` form/JSON/seed; archive contents (build URLs under /ContactFoot, 23 codes, pages.json, no .env/sqlite/hot/tests/LOGINS/node_modules) | Pass, 2 minor fixed by tester (B17, B18), 2 cosmetic/info open (B19, B20) | Claude tester agent |
| 2026-12-15 | Update tars in `deploy/make-release.ps1` (b0d0aab) | All in a scratch clone (real `releases/` untouched, nothing uploaded). Update since 082157c: exactly `resources/views/deploy/form.blade.php` + `public/build` (manifest + 36 assets, base `/ContactFoot/build/`, no `/build/` root URLs) + RELEASE-README/DELETE; same `./` layout as the server's full tar; extracted over that full tar in a `ContactFoot` folder: blade file = HEAD, every manifest file present, no nested folder. `-Full`: 6648 files, no .env*/sqlite/tests/node_modules/.github/LOGINS/hot, storage only .gitignore, no dev packages in vendor or `packages.php`, autoload works. Dirty tree (modified and untracked) refused with the file list; same commit → "Nothing changed", no tar; `-AssetUrl ContactFoot` refused; `-AssetUrl ''` rebuilds with `/build/`. One commit with `composer remove laravel/tinker` + `git mv` robots.txt + deleted logo.svg + `my file.txt` + `café.txt`: composer.json/.lock, vendor (31 symfony pkgs, autoload OK, tinker gone from packages.php), new names shipped; delete list = old robots.txt, logo.svg, `vendor/laravel/tinker/`, `vendor/nikic/php-parser/`, `vendor/psy/psysh/`; SSH `rm` lines quoted. `-Since 082157c` / `HEAD~1` OK; bad `-Since` and unknown last commit refused. last-release.json correct after each run; history.json 7 entries, valid JSON (PS and node). Linked: README steps vs script; `make-first-deploy-db.ps1 -OutDir <scratch>` (17 users, only database/database.sqlite); `php artisan test` 146 passed (incl. `/_deploy` form) | Pass; 1 minor (B21 empty update tar) + 1 info (B22 stale files on the server) open; 3 wording fixes by tester (bad `-Since` message, RELEASE-README, README first upload = full tar) | Claude tester agent |
| 2026-12-15 | Opportunities page + real Home numbers (7ee0fac) | Edge (Playwright) at 1366×900 and 390×844 in fr, en, ar (rtl) on a copy of the database (own PHP server on :8013, demo db untouched by the test): guest (13 offers, no draft/hidden; Save/Apply/Report/Saved open the sign-in dialog; ?saved=1 ignored); filters role/position/type/continent/country/search all in the URL, survive reload, dependent filters dropped, Clear; bad query values (role=admin, shown=-5/99999/abc, arrays) → 200; show more (38 offers: 20 → 38, shown=40, save keeps it, filter resets it); test@: Saved (n) up/down, Saved filter, apply with video (default checked) and without video / empty message, 2001-char message refused, "Application sent", My applications updates, links to the card; offer checker (example high 100/100, clean text low, blank ignored) in 3 languages; report fake_club keeps the offer, asks_for_money hides it + "Offer removed · reported by users" in Latest on the board, audit_log `offer.hidden` actor null by=system; club loses verification → offer gone + audit `club.pending`/`offer.hidden`; club@ no Apply/no match, Home counters 4→5 received, 1→2 new; coach@ applies to a coach offer (no Apply on player offers); minor@ blocked (guardian message, link to passport, direct POST refused); ward@ applies; guardian/agent/admin/newclub; Home as player/coach/club/guest/minor: real numbers, positions/countries translated (no raw codes), recommended jumps to the highlighted card (desktop + phone), counter/step links; dialogs fit on phone; no horizontal overflow; subfolder: subfolder build in XAMPP Apache at /ContactFoot/ — filters, show more, save, Saved, apply, report, Home links and recommended jump stay under /ContactFoot, no request outside it; linked: sign-in through the Apply dialog (stays on the filtered page), language picker keeps filters (desktop + phone menu), bell, account popup; `php artisan test` 164 passed, backend + mobile `npx tsc --noEmit`, `npm run build` | Pass; 1 minor fixed by tester (B23 French "Attaquante"); open: B24 no bell notification on apply (feature not built), B25 recommended keeps applied offers, B26 cosmetic (fr colon, continent order), B27 My applications link without card, B28 info. Admin audit-log page not built yet: checked in the database | Claude tester agent |
| 2026-12-15 | Re-test of agent A follow-ups: sign-up offers 8 account types, B14 (language after sign-in), B15 (phone Sign in icon) | Edge (Playwright) on a copy of the database (own PHP server on :8014; owner's :8000 server and real db untouched). Sign-up: role list = player, coach, club, academy, agent, scout, photographer, sponsor in prototype order, labels translated in all 8 languages (ar on phone); registered one of each through the create-account dialog from a filtered Opportunities page (stays on the page, dialog closes, users.role correct, language saved), account popup shows the role, Home: club/academy club counters, player/coach player counters + "Create your passport", others player counters (B28); /opportunities 200 for each; POST /register role=admin / ADMIN / superadmin → 422; phone (360 px) sign-up in German as sponsor with phone: dialog fits, role+language de saved, account popup fits, sign out → icon back. B14: scout (de) with no cookie and English browser → de, db stays de; guest picks fr → sign in through dialog keeps fr, same filtered page, db fr, fr after sign-out, fresh browser → fr; photographer (en) with Arabic browser and no cookie → en; picks de → keeps de, db de; picker zh while signed in → db zh, fresh browser zh; /login page with ru cookie → ru, db ru; phone ar via the mobile-menu picker → scout keeps ar/rtl, db ar. B15: 8 languages × 320/360/390/414/640/768/1024/1280/1366 px (440 checks): aria-label/title/sr-only text = translated "Sign in", icon only 44×44 below 640, text on one line from 640, header 64 px, no overflow, button and hamburger on screen; icon at 320 opens a fitting, translated sign-in dialog; hamburger opens the menu. Linked: sign-in dialog, account popup, language picker (desktop + phone menu), Opportunities after sign-up/sign-out; `php artisan test` 164 passed, `npx tsc --noEmit`, `npm run lint`, `npx prettier --check resources/`, `npm run build` | Pass; 1 comment fix by tester (`SetLocale` docblock); B28 extended (photographer/sponsor, club "Complete your passport" text), no new bug | Claude tester agent |
| 2026-12-15 | Re-test of B19, B20, B24–B28 (5112d2f) | Edge (Playwright) on copies of the database (own PHP server on :8030; owner's :8000 server and real db untouched). Home as club@, newclub@, academy@, admin@, agent@, scout@, photographer@, sponsor@, test@, coach@, minor@, guest × fr/en/ar × 1366/390 px (1,320 checks): right mode and heading per account type, counters = raw-SQL counts (club 1/4/1, newclub 0, academy 1/0/0, admin 1 club to verify / 1 report / 13 open / 0 new, latest offers 1,6,2), no passport/virtual-trial text for clubs, admins, agents, scouts, photographers, sponsors, translated labels, no raw codes, rtl in ar, no overflow, every Home link < 400, offer links open and highlight the card. `?offer=`: from a filtered list (My applications), past "show more" (38 offers; focus card on top, Save and Apply work from it), closed (deadline yesterday), hidden (admin) and club-unverified offers read-only (no Save/Apply/Report, "closed" note, "Application sent" kept) for applicant, club member, admin and newclub's own draft; agent, coach, ward, guest and other clubs get "This offer is no longer available."; 999999/0/abc/-1/99999999999/1e3/offer[]=1 → 200. Apply: test@ (fr title "Candidater : Milieu offensif") and ward@ apply, minor@ blocked (guardian message, direct POST refused); club@ bell badge 1, "Nouvelle candidature pour FC Rivière-Nord" / en / ar, panel on screen on phone, link opens and highlights the offer; academy@ gets ward's; applicant gets none. B25 recommended skips applied offers (fr/en/ar); B26 continents Africa first. XAMPP Apache at /ContactFoot/ (build with ASSET_URL, own .env and db copy; removed after): `/ContactFoot/build` 404 at the same address, `/ContactFoot` → `/ContactFoot/`, `/images` 404, `.env`/sqlite 403; apply + bell + Home + My applications + closed offer + missing offer all stay in the folder, no request outside it; `_deploy/run` logged `WARNING: Deploy page run` with LOG_LEVEL=warning, token not in log. Linked: language picker and sign-in through Apply keep `?offer=` (desktop + phone menu), account popup; `php artisan test` 176 passed, backend + mobile `npx tsc --noEmit`, `npm run lint`, `npm run build` | Pass; 1 minor (B29 folder listing at `/ContactFoot/public`, caused by the B19 fix) + 1 cosmetic (B30 root folders → `/public/` address) logged, not fixed. Note: hero button "See my offers" also shows for admins/agents/scouts (pre-existing wording) | Claude tester agent |
| 2026-12-15 | My space › My passport + Edit popup (40e5a3d) | Edge (Playwright) on copies of the database (own PHP servers on :8040/:8041; owner's :8000 server and real db untouched). /passport as test@, coach@, minor@, ward@, guardian@ (no passport → "Create my passport", wards note), club@, admin@, agent@ (other-role message), guest (sign-in) × fr/en/ar × 1366/390 px (540 checks): mode, hero, name/score, minor and guardian notes, Edit and `?edit=1` open the popup inside the screen (Save reachable on phone), rtl in ar, no raw keys, no overflow; compared with myspace_mypassport.png and editmypassport_popup1/2.png (layout as prototype; ratings replaced by real completeness, upload/share/data saver "coming soon", date of birth instead of typed age). Edit + save in fr/en/ar (bio, video link, height; card, tags and 90 % update; popup closes); translated errors shown in the popup for height 90, `javascript:` link, future date of birth, cleared date of birth, and under the card for the same country twice. Direct requests (64 checks): height 90/231/1.8, 8 bad links (javascript/data/vbscript/ftp/…), age 7/80, d/m/Y, 2005-02-30, empty/101-char name, coach speciality as position, XX country, arrays → 422 with passport.errors.* keys; user_id/plan/completeness/role/id/created_at/second_nationality ignored on PUT; POST → 405; club/admin/agent PUT and PATCH → 403 (no profile created), guest → 401, coach PATCH countries → 403; throttle 30/min → 429; coach: licence_checked_* never taken from the request, other edits keep the check, changed licence clears it, duplicate/unknown languages and player positions refused, player-only fields ignored; minor: adult date (and 18 today) refused with minor_locked, 18 tomorrow and younger allowed, clearing refused; adult saving a minor date → public video becomes verified_clubs and the date is then locked (B33). Linked: Home counter = passport score (test@, coach@), "complete passport" step has `?edit=1` only when the next item is in the form and opens the popup, "add date of birth" (player without date) and "create passport" (new player and coach via sign-up) open it; first save creates the profile, create panel and step disappear; Opportunities card % and "Next:" link (popup when in the form) update after saving (80 → 90 %, next photo); match scores change after position → goalkeeper and date of birth → 1990; Apply blocked "date of birth required" → passport (B32 fixed), after saving a date it is no longer blocked. XAMPP Apache at /ContactFoot/ (copy with own .env, db copy, ASSET_URL build; removed after): same linked + edit/validation scripts pass, all links and saves stay in the folder, no request outside it. `php artisan test` 218 passed, backend + mobile `npx tsc --noEmit`, `npm run lint`, `npm run build` | Pass; 2 minor fixed by tester (B31 same country twice via one-field request, B32 Apply date-of-birth link opens the popup); 1 minor (B33 adult locked after typing a minor date) + 1 cosmetic (B34 `?edit=1` stays in the address) logged, not fixed | Claude tester agent |
| 2026-12-15 | My space › My career + B33 confirm + B34 `?edit=1` (1d3de99) | Edge (Playwright) on copies of the database (own PHP server on :8050; owner's :8000 server and real db untouched). /career as test@, minor@ (player), coach@ (passport message + link), club@ / admin@ (other-role message with translated role), guest (sign-in button opens dialog) × fr/en/ar × 1366/390 px (324 checks): mode, rtl, totals = SQL sums, every type and level label translated (incl. "Development" for the new `academy` type in the list and the Type options), no raw keys, no overflow; compared with myspace_mycareer.png (same layout; Edit link, "Until" year and check note added). UI in en/fr(phone)/ar: translated errors for future year, empty club, end before start, -3 / 1000 stats, year before birth; add (Development entry, list + totals update, form reset), edit a club-confirmed entry (reset note, prefilled, Cancel, save → Declared), Request a check → "Check requested" + note, delete (confirm text, dismiss keeps, accept deletes). Direct requests (44 checks): 17 invalid bodies → 422 with career.errors.* (future year/end year, end<start, before birth, text/empty year, -1/1000/"ten"/1.5 stats, 121-char club, blank club, 201-char details, bad/upper-case type, arrays), nothing saved; 120/200-char, 999 stats, year = birth year, end next year accepted; posted verification_level / verification_requested_at / player_profile_id ignored; unchanged PUT keeps club_confirmed; check on a confirmed entry ignored, second check keeps the first time, edit clears it; another player's entry PUT/DELETE/check → 403, missing → 404; coach/club/admin → 403, guest → 401; player without passport: 1949 → year_range and no profile, first entry creates the passport (name from account); throttle 429. Linked: "See my career" and passport "Add" (career item) → /career; deleting the last entry: passport 90→80, Home counter and Opportunities card follow, Next: Career entry (→ /career after B35 fix); first entry added: back to 90, Next: photo. B33 and B34 re-tested (see their entries). XAMPP Apache at /ContactFoot/ (copy with own .env, db copy, ASSET_URL build; removed after): career add/edit/check/delete, linked links, B33, B34 all stay in the folder, no request outside it. `php artisan test` 250 passed, backend + mobile `npx tsc --noEmit`, `npm run lint`, `npm run build` | Pass; B33, B34 confirmed fixed; 1 minor (B35 Opportunities Next link) + 1 cosmetic (B36 stat boxes in ar phone) fixed by tester. Note (not logged): year column width differs ("2025/26" vs "2024") so club names don't line up across rows, as they do in the prototype | Claude tester agent |
| 2026-12-15 | My space › Video studio (77e4295): upload/watch/rename/visibility/delete, `/media/{id}/stream`, passport media controls | Edge (Playwright) on copies of the database (own PHP server on :8070; owner's :8000 server and real db untouched, `media` still 6 rows). Test videos made in Edge with WebCodecs + mp4-muxer/webm-muxer: 10 s H.264 MP4, the same as QuickTime MOV (`video/quicktime` by finfo), 10 s VP8 WebM, 20 s 720p MP4 (6 MB). Views: test@, coach@, minor@, guardian@ (player without date of birth), club@, admin@, guest × fr/en/ar × 1366/390 px (378 checks): mode, rtl, upload area on screen, minor / no-DOB notes, other-role message, guest sign-in dialog, no raw keys, no overflow; layout matches myspace_visualstudio.png (upload box, dark player, tag buttons, clips panel + AI edit) with a "My videos" list added and tagging/clips/AI edit marked "coming soon". Upload (test@ en desk, coach@ ar phone, ousmane fr phone; 147 checks): progress bar moves under a throttled network (2 → 71 %), "Video added", row (title, category, verified_clubs, duration 10/20 s, `videos/{user}/{uuid}.{mp4,mov,webm}`), file on disk, new video plays at once; MP4, MOV and WebM play and seek (Range → 206, seek to 7 s / 15 s), clicking a title switches the player; rename (trimmed; empty → untitled label), category (none / other), Cancel keeps; visibility public ↔ verified clubs saved; delete confirm (dismiss keeps; accept removes row and file). Bad uploads (39 checks): text and HTML renamed .mp4/.mov and WebP renamed .webm → translated "Format not accepted", nothing stored; WebP picked as is and 45 MB → client error, Upload disabled; real WebM named .mp4 stored as .webm; direct requests: no file, text body, bad visibility/category, 101-char title, seconds -1/abc → 422 with video_studio.errors.*; posted user_id/kind/video_uid/file_path ignored; throttle 10/min → 429; 20 videos → "full" note, input disabled, 21st direct → too_many; missing file → player error text; club@/admin@ upload 403, PATCH/DELETE someone's media 403 (also another player), guest 401, missing media 404; PATCH bad values 422. 45 MB direct → raw 413 (B38); 40 MB − 200 B through the page → raw 413 modal (B37, fixed). Stream (71 checks): owner link 200 (video/mp4, private no-store, nosniff, inline, Accept-Ranges), Range 100-199 → 206; expired (valid HMAC), changed token/expires/id, missing parts, arrays, `1e12`, upper-case token → 403; owner's link used by club@ or a guest → 403; Cloudflare-id demo video and unknown id → 404; policy matrix with each viewer's own link: adult verified_clubs video → owner, club@, academy@, admin@ yes; newclub@ (pending), agent, scout, coach, other players, guardian, minor, guest no; adult public → everyone incl. guest; minor@'s and ward@'s videos → owner, verified clubs, admin (and guardian@ for ward) only; minor's video forced public in the db → still no guest/agent/player/unverified club; club unverified → 403; public → verified clubs or owner's date of birth removed → the same guest link 403 at once. Minors (42 checks): minor@ (fr phone), ward@ (en), guardian@ (no DOB, no passport, ar), awa (passport, DOB cleared, en phone): "Public" disabled in the upload and row selects and on My passport, note shown, direct POST/PATCH public → 422 public_minor / public_no_dob, nothing public in the db; an old public-marked video of a no-DOB player shows "not public yet" and can be switched back. Linked (23 checks): My passport lists the new upload, visibility change and delete from there; Opportunities Apply: newest upload attached by default (checkbox checked, its title), application media_id = upload; deleting it in the studio → application kept with media_id null, file gone, academy@ still counts it on Home and has the bell notification, video no longer offered in the next Apply; deleting the last (demo) video on My passport → score 65 → 45 (video item off), "No videos or photos yet", Opportunities card "No video yet", "Add videos and photos" → /video-studio; account erase (Settings › Delete account) removes the user's rows and files (empty `videos/{id}` folder stays). Release safety: `make-release.ps1` takes only `git ls-files` (storage/app/private is git-ignored except .gitignore), `Test-Shipped` drops `storage/*` except .gitignore and the final check refuses any storage file — videos cannot enter a -Full tar (read, no tar made). XAMPP Apache at /ContactFoot/ (copy with own .env, APP_DEBUG=false, db copy, ASSET_URL build; removed after, Apache stopped): upload, watch link `/ContactFoot/media/{id}/stream`, play + seek, rename, visibility, guest link, passport and Opportunities links, delete (file removed from the copy's storage), format error, all in en desk + ar phone; no request outside /ContactFoot except Google Fonts (20 checks). `php artisan test` 269 passed, backend + mobile `npx tsc --noEmit`, `npm run lint`, `npm run build`. All uploaded test files deleted from storage/app/private | Pass; 1 minor fixed by tester (B37 upload size margin), 1 minor open (B38 raw 413 for oversized requests) | Claude tester agent |
| 2026-12-16 | My space › Virtual trials (706d954): VirtualTrialsController, VirtualTrial/Submission/Video, VideoUpload refactor, spec 43, DemoSeeder trials | Edge (Playwright) on copies of the database (own PHP server on :8090; owner's :8000 server and real db untouched: still 0 trials, 6 media). Seeding: `db:seed` on a copy of the owner's already-seeded db adds the 3 demo trials + 3 sent trials (club@ has 3 to review), a 2nd `db:seed` adds nothing (3/3/12/18 rows); `migrate:fresh --seed` then `db:seed` on a fresh copy: same counts, no error; production seed still skipped. Views (354 checks): guest, test@, minor@, ward@, guardian@ (no DOB), coach@, agent@, admin@, club@, newclub@, academy@ × fr/en/ar × 1366/390 px: mode, rtl, hero, guest sign-in note, other-role note with translated role, block reason per player (minor guardian_required, guardian date_of_birth_required, ward none), club sees only its own trials, no raw keys, no overflow; layout matches myspace_virtualtrials.png (cards + numbered drills + yellow send button; demo Cloudflare videos show "cannot be watched here yet"). Player (test@ en desk, ward@ ar phone; 64 checks): existing video (default newest), new MP4/WebM/MOV upload per drill (verified_clubs, titled with the drill, file stored, listed in Video studio), fake .mp4 → format error, nothing stored; change, remove (send disabled again), direct send with a missing drill refused; own drill video plays; send → status sent, note, "Video sent" tags, no Change/Remove, card status, club bell; after sending, direct attach/detach/upload/send refused (nothing changed, no file stored). Club (club@ en desk + fr phone, 56 checks): received/new counts = SQL, no drafts, watches test@'s 4 videos, decisions seen (no bell) / shortlisted / declined (bell each time, B41); form errors in the page (empty, 1 drill, past deadline, free unticked, ages 30>20), UI stops at 6 drills, valid post → `?trial=<new>` selected, close (confirm) → Closed, no Close button; newclub@ "must be verified" + direct POST 422 (own pending club / other club); academy@ only Académie Horizon, ward's trial to review. Minors and bells (32 checks): minor@ (fr phone, ar desk) and guardian@ blocked with note + passport link (`?edit=1` opens the popup for the date of birth), direct attach/send refused, nothing stored; academy decisions on ward → ward + guardian bells (none for seen); bells in en/ar/fr: guardian, ward, club (`trial_received`), test@ → `virtual-trials?trial=<id>` with the trial selected. Security (86 checks): PATCH another club's / a draft submission, close another club's trial, players/admin/coach/agent posting or reviewing → 403, guest → 401 / login; bad statuses (draft, sent, unknown) refused; posted status/published_at/created_by/id ignored; 19 bad trial bodies (free 0/missing, 1/7/duplicate/unknown drills, deadline past/missing/>1 year/d-m-Y, coach position, XX, age 13, min>max, 121-char/blank title, other club, arrays) → 422 with virtual_trials.errors.*; other player's media, drill not in trial, unknown drill, media abc/missing, closed trial → translated errors; unknown trial 404; academy `?trial=<club@ trial>` shows only its own; ward's trial video: newclub (pending), other player, minor, agent, coach, guest 403 — verified clubs, admin, guardian, owner 206; adult's drill video: other player, guest, newclub 403. Verification loss: Lakeshore pending → its trial gone for players and guests, attach refused; FC Rivière-Nord pending → gone for guests, test@ keeps its sent trial read-only, club@ no review list, review/watch/post refused. Linked (25 checks): Home "virtual trials sent" counter = SQL for 6 players, "Take your first virtual trial" only with no sent trial and opens /virtual-trials; Copy my data has the user's submissions with drills, no other players; Video studio lists drill uploads, deleting a sent drill video removes row + file, trial rows kept with null → club sees "(video deleted)" (player side was empty: B40, fixed); Video studio upload and Opportunities Apply with video still work (shared VideoUpload). B39 found: 12 drill edits then Send → raw 429. XAMPP Apache at /ContactFoot/ (copy with own .env, APP_DEBUG=false, db copy, ASSET_URL build, config cached because threaded Apache on Windows lost .env values; removed after, Apache stopped; 15 checks): player upload/attach/watch/send, Home counter and menu links, academy watch + decision, bells, club post/close/card switch, guest sign-in dialog — all under /ContactFoot, no request outside it except Google Fonts. `php artisan test` 286 passed, backend + mobile `npx tsc --noEmit`, `npm run lint`, `npm run build`. All uploaded test files deleted from storage/app/private | Pass; 1 major open (B39 shared throttle counter → raw 429), 1 minor fixed by tester (B40), 1 minor (B41 bell on every decision change, decision) + 1 cosmetic (B42 delete text) logged. Notes (not logged): trial age range is not checked (ward, 15, can send the 18–23 trial; offers behave the same); a video keeps the title of the drill it was first uploaded for when reused for another drill | Claude tester agent |
| 2026-12-16 | Fixes B38, B39, B41, B42 (b79c289): named rate limiters, 429/413 notice (`request-notice.tsx`, `bootstrap/app.php`), 413 page, one bell per trial decision, delete text | Edge (Playwright) on copies of the database (own PHP server on :8097, demo trials seeded in the copy; owner's :8000 server and real db untouched). Normal fast use (no 429, no notice): 6 Video studio uploads in a row, then 18 drill edits (4 attach, 10 change, 2 remove + re-add) and Send → sent; club@ 12 decision changes then Publish → published; 25 passport + 18 career edits; 32 save/unsave clicks. Past the limit (en desk, fr phone, ar desk, ar phone; 4 users): 20 applies then Apply in the UI → 429, translated notice on top of the open dialog (no raw modal, nothing stored, dialog and Send stay usable, inside the screen in rtl, hides after 10 s); 10 reports then Report → same; save and passport still work for that user, another user not limited, apply works again after a minute. Notice keys present in all 8 locales. Guests: every limited route needs sign-in (auth runs before throttle → login); the login limit per email+IP shows Laravel's form message (in English on the fr login page: starter-kit page, not part of this task). 413: 45 MB file from a stale page (limit raised in the page) in Video studio and a trial drill → "too big" notice in en/fr/ar desk + phone, form kept, nothing stored; plain direct request → site 413 page "413 Content Too Large"; with XAMPP's display_errors=On PHP prints its warning first and the status becomes 200 (local only, as noted in B38; 413 with display_errors=0). Bells: seen → none; seen→shortlisted→seen→shortlisted = 1; shortlisted→declined = 1 "not selected"; after the player reads it, a change adds 1 and the read one stays; ward@ (academy@ trial) and guardian@ the same; guardian read + change → guardian's read bell kept + 1 new, ward's unread one replaced. Delete confirm in Video studio and My passport = new text in all 8 languages. XAMPP Apache at http://localhost/ContactFoot/ (copy with own .env, APP_DEBUG=false, APP_ENV=production, db copy, ASSET_URL build, config cached; removed after, Apache stopped): normal fast use, limits en desk + ar phone, 413 fr, bells, delete text in 8 languages, linked — all under /ContactFoot. Linked: Opportunities apply (with video) / save / unsave / report, Virtual trials attach/upload/change/remove/send and club decisions/publish, sign-out/in, language picker fr/ar (rtl)/en. `php artisan test` 291 passed, backend + mobile `npx tsc --noEmit`, `npm run lint`, `npm run build`. Uploaded test files deleted from storage/app/private | Pass; 1 minor fixed by tester (B43 closing the notice also closed the open dialog) | Claude tester agent |

- 2026-12-15: B21, B22 not fixed in the script by owner's choice; handled by hand when making a tar (CLAUDE.md, tar checklist).
| 2026-12-16 | Age range on offers and virtual trials (Q16, e25f192): `User::ageRangeBlockReason` in `applyBlockReason`/`trialBlockReason`, Apply popup + trial note texts, Home recommended | Edge (Playwright) on a copy of the database with the demo trials seeded (own PHP server on :8098; owner's :8000 server and real db untouched: still 0 trials) and a fresh `migrate:fresh --seed` copy (:8099). test@ (21): Horizon offer (16–18) → "This offer doesn't match your age · This offer is for players aged 16–18." (no Send, no passport button), direct POST apply → `age_out_of_range`, nothing stored; Rivière-Nord trial sent through the UI, Lakeshore by direct attach + UI send; Horizon trial (15–19) note "This trial is for players aged 15–19.", direct attach refused, raw-inserted full draft + direct send refused (stays draft). Order: ward@ (15) age message on Horizon (16–18) and Atlas (19–25); minor@ (16, no guardian) guardian message + passport button on Horizon offer/trial (in range), age message on 19–25 offer / 18–23 trial; guardian@ (no DOB) gets date_of_birth_required first on every offer and trial; ward@ uploads a drill video and sends the Horizon trial (ar phone). Home recommended: test@ 2,5,7 = top 3 in-age, not-applied offers by match; minor@ only the 16–18 offers; ward@ none; board still lists out-of-age offers with their match score, order by match unchanged. Coaches: coach@ (38) applies to a coach offer without range, second apply → already_applied; coach offer set to 40+ / up to 35 → "This offer is for coaches aged 40 and over / up to 35", direct apply refused, 30–45 accepted. Texts in en/fr/ar × 1366/390 px (60 checks): popups and trial notes for between / only min / only max ("Ages 22+", "Up to age 19", "Dès 22 ans", "Jusqu'à 19 ans", "من 22 سنة", "حتى 19 سنة"), card meta, rtl, dialogs inside the screen, no raw keys, no overflow; trial "16+" with the player inside → meta shown, no note. Linked: club@ / academy@ review and shortlist sent trials (incl. ward's), one application per offer, DOB and guardian rules, match ranking. `php artisan test` 299 passed (after updating the demo-data test), backend + mobile `npx tsc --noEmit`, `npm run lint`, `npm run build`. Uploaded test video deleted from storage/app/private | Pass; 1 minor fixed by tester (B44 demo ward@ fits no offer/trial: Horizon trial 15–19, README + tasks_done_today lines); 1 cosmetic logged (B45 Home text for a player no offer accepts) | Claude tester agent |
| 2026-12-16 | My space › Training (19b976a): /training, `training_lesson_completions`, `training_lessons.json`, badge, Home training step; B45 Home recommended empty text | Edge (Playwright) on a copy of the owner's db (own PHP server on :8101; owner's db untouched: 0 completions) and under XAMPP Apache at /ContactFoot/ (copy with own .env, APP_DEBUG=false, APP_ENV=production, codes copied to database/codes as in a release, ASSET_URL build; folder removed and Apache stopped after). Guest: 6 lessons readable (title, 3 points, quiz), answering opens the sign-in dialog, note shown; guest POST → /login, nothing stored. test@ (player) and coach@: wrong then right answer on all 6 lessons (red "Not quite…", green "Correct!", ✓ in the list), progress kept after reload, at 5/6 no passport tag / Home step "Training: 5/6", at 6/6 "Contactfoot Ready badge earned" on the page, yellow tag on My passport (link to /training), Home step gone; layout matches myspace_training.png. Direct POSTs: wrong → `training.wrong`, answer 3/-1/"x"/missing/1.5 → `training.errors.answer`, unknown or wrong-case lesson → 404, GET → 405, suspended → 403, guest → login; right answer stored once, a wrong answer after finishing keeps it; `/training`, `/`, `/passport` props never contain answers. 8 languages × 1366/390 (guest + test@ training, test@ passport, ward@ Home): rtl for ar, no overflow, no raw keys, dialog inside the screen. Home for test@, coach@, ward@, minor@, guardian@, club@, admin@, agent@, guest: training step only for players/coaches; Recommended empty reason passport / no_match (ward@ at 50 % and 100 %) / guest text. Linked: My space menu and services card without "coming soon"; data export has `trainingCompletions`; deleting the account (DELETE settings/profile) removes the rows; release: `make-release.ps1` maps `packages/shared/src/codes/*` to `database/codes/` (update and full), `training_lessons.json` is in the diff since the last release commit 2307825, `config/codes.php` reads database/codes when packages/ is absent (checked under Apache). `php artisan test` 309 passed, backend + mobile `npx tsc --noEmit`, `npm run lint`, `npm run build`. Note (not logged): Home step word differs from the menu in some languages (es "Formación" vs menu "Entrenamiento", ar "التكوين" vs "تدريب", ru "Обучение" vs "Тренировка"); the no_match "Virtual trials" link leads to an empty list where no trial is published (owner's db: 0 trials) | Pass; 1 minor logged (B46 quiz answers in the JS bundle); B45 follow-up fixed by tester ("Send your first application" hidden when no open offer accepts the age) | Claude tester agent |
