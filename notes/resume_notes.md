# Resume notes

Written by Claude when work stops (end of day, session limit close, user stops agents).
Newest entry on top. Each entry says: where we stopped, what is half-done, what to do first next time, and time estimate.

How to resume: open the project and tell Claude "read notes/resume_notes.md and continue".

---

## 2026-12-14 (2nd pause) — DONE later the same day: subfolder support finished, tested and committed; first tar built (releases\contactfoot-2026-12-14_1538.tar.gz + contactfoot-first-db-2026-12-14_1542.tar.gz). Still paused: agents C, D and the sign-up tester (see the pause entry below).

### (old) subfolder task paused mid-way

**Paused:** agent E (developer): make the site work in /ContactFoot/ on the test server, plus the first-deploy kit.
Its unfinished, untested changes are in the working tree (NOT committed):
- Changed: HandleInertiaRequests, AppServiceProvider, bootstrap/app.php, config/app.php, public/index.php, app.tsx, ssr.jsx, app-header, app-sidebar, site/account-menu, language-picker, notification-bell, site-header, settings layout and pages, lib/site.ts, coming-soon, home, types/index.ts, packages/shared/src/nav.ts.
- New: backend/.htaccess, DeployController.php, resources/views/deploy/, routes/deploy.php, tests/Feature/SubfolderDeployTest.php.
- It stopped while writing the deploy controller, routes and view, so expect gaps there.

**Next time (about 1.5–2.5 h):**
1. Run `git diff` and review agent E's changes. Run `php artisan test`, `npx tsc --noEmit`, `npm run build`.
2. Finish: the deploy endpoint (token, 404 when not set); deploy/env.testserver.example; the -AssetUrl option in make-release.ps1; the first-deploy database kit.
3. Test locally under XAMPP Apache at /ContactFoot/ (Playwright + Edge), then run a tester on the root install too.
4. Build the first full tar for https://testcaresortwork.co.in/ContactFoot/ (asked for) plus the database file, and write the deploy steps for the owner.
5. Update the README and notes, commit, push.

Still paused from before: agent C (Opportunities + Home numbers), agent D (update-tar script, draft in deploy/make-release.wip.ps1), tester for the sign-up account types.
No Apache junction was created and no new tar is in releases/.
## 2026-12-14 (Mon) — paused at owner's request (session limit 90%)

**State:** all agents stopped. Everything committed and pushed at pause. `php artisan test` = 134 passed, `npx tsc --noEmit` clean.

**Done today** (details in `tasks_done_today.md`, `work_done.md`):
- Database layer + safety rules + match score + demo data (agent B), tested, 7 bugs fixed (B3–B9).
- Website frame: menu, 8 languages + RTL, bell, sign-in/account popups, footer, coming-soon pages, Home layout (agent A), tested in Edge desktop/phone, bugs B10–B16 fixed.
- 9 account types like the demo (B data + A sign-up), club loses verification → offers hidden.
- All page + popup screenshots received (`page screenshots/`, named `menu_submenu.png`).
- Client letter `notes/requirements.md`; README quick start + logins + `composer run preview` (not yet tried by owner).

**Half-done — continue first next session:**
1. **Tester for agent A's follow-ups** (sign-up 8 account types, language kept at sign-in B14, phone Sign-in icon B15) was stopped before reporting → re-run that tester. ~30 min.
2. **Agent C: Opportunities page + real Home numbers** was stopped mid-task. Partial code exists and tests pass: `backend/app/Http/Controllers/OpportunitiesController.php`, `OfferActionsController.php`, `HomeController.php` changes, plus pages/components under `backend/resources/js` (check `git log -1 --stat`). Its i18n spec file was not written yet. Restart a developer agent with the original brief (Opportunities per `opportunities.png` + `apply_popup.png`; honest AI panels: rule-based scam checker in packages/shared, scouting panel shows real recent offers; Home real stats/counters/recommended offers), telling it to continue from the existing files. Then tester. ~2–3 h agent time.
3. **Agent D: release script (full + update tars)** stopped mid-task. Its draft is saved as `deploy/make-release.wip.ps1` (untested, do not use). The working script is still `deploy/make-release.ps1` (full tar only). Restart: modes `-Full` / default update since `releases/last-release.json`, refuse on uncommitted changes, DELETE list for removed files, vendor only if composer.lock changed, build with `ASSET_URL=/ContactFoot`; test only in a scratch clone (never leave tars in `releases/`). Then tester. ~1 h.

**Next after that (order):**
4. Subfolder support for the test server https://testcaresortwork.co.in/ContactFoot/ (base-aware links: hard-coded "/" links in account-menu, site-header, coming-soon, app-header, app-sidebar + fetch URLs; `.htaccess`; test under XAMPP Apache at http://localhost/ContactFoot/). Then the first full tar — only when the owner asks / end of day.
5. Pages one by one from the screenshots, 2–3 agents in parallel with separate files, each followed by a tester: My space (passport, career, video studio, virtual trials, training, scholarships, messages, protect), Network (6), Football (3), Data (5), Plans, Administration.
6. Phone app (Expo) frame, then screens.

**Waiting for owner:** whether to push `page screenshots/` to the public GitHub repo (currently NOT pushed). Access to the test server when the first tar is ready.
**Waiting for client:** everything in `notes/requirements.md`.

**Owner's rules (also in CLAUDE.md + memory):** agents do the work, main session stays in chat; tester after every task incl. linked features; keep `tasks_done_today.md` (top: done today; bottom: agents working now), `work_done.md`, `test.md` updated; tar only at end of day or when asked; push to GitHub at end of day.

**Time estimate:** items 1–3 ≈ half a day; subfolder + first test-server tar ≈ half a day; the 23 remaining pages ≈ 1–2 pages per agent-hour with testing → roughly 4–6 working days; phone app after that.

## 2026-12-11 — end of day (setup finished)

**State:** clean. Everything committed and pushed (`5c39faa` on `main`). No agents running, nothing half-done.

**Done today:** project setup only — see `work_done.md` section 0.

**Start next session (Monday) with:**
1. Run `. .\dev-shell.ps1`; check `notes/questions.md` for answers from the owner.
2. Phase 1, weeks 1–2: final data model (14 tables from the spec) as Laravel migrations + models.
3. Wire `packages/shared` into both `backend` and `mobile` (npm workspaces or path alias).
4. Install Sanctum for the app API; add roles to users.

**Blocked by owner:** nothing yet. Q2 (sign-in method) is needed before sign-in work starts.

**Time estimate:** Phase 1 (version 1) ≈ 16 weeks for a 6-person team per the spec; with Claude doing most coding, plan per task in `work_done.md`.
