# Contactfoot

Marketplace connecting African football players and coaches with verified clubs, safely.
Spec: `E:\Projects\claude\docs\Contactfoot web and app technical plan and spec.pdf` (version 1 = core marketplace, 7 pages, French + English).
The prototype (claude.ai artifact BuwehYBcuJWNV5ETdfR3MH) is the design reference only, not code to reuse.

## Layout
- `backend/` – Laravel 12 + Inertia + React + TypeScript + Tailwind (website, club dashboard, admin console) and the JSON API for the app (Sanctum, to add).
- `mobile/` – Expo SDK 58 (React Native 0.88, Expo Router). See `mobile/AGENTS.md`: always `npx expo install`, check versioned Expo docs.
- `packages/shared/` – TS code shared by both: code lists, types, translations, match-score rules. Not wired into either app yet.

## Scope decisions (2026-12-14, deviate from the PDF)
- Build **every** page of the prototype, not only version 1. Design reference: `E:\Projects\claude\docs\prototype\contactfoot-prototype-2026-12-14.html` and screenshots in `page screenshots/`. Rebuild screens with real data; don't copy prototype code.
- Screenshot names are `menu_submenu.png` (e.g. `myspace_mycareer.png` = My space › My career). Owner's spellings may differ from menu labels: `myspace_contactfootproject` = Contactfoot Protect, `myspace_visualstudio` = Video studio.
- All 8 languages now: fr, en, es, pt, de, ru, zh, ar (Arabic right-to-left), from the prototype's translations.
- Sign-in: email + password now; phone SMS code later.
- Work is delegated to agents (user stays in chat with the main session); a tester agent follows each task. Later work (e.g. the phone app) is added unmarked to `notes/work_done.md`.

## Stack decisions (deviates from the PDF)
- Laravel replaces Supabase; access rules live in Laravel policies, not Postgres row-level security.
- Web is Laravel + Inertia, not Next.js, so the whole website can run on **shared hosting** (user requirement). Do not add anything that needs a long-running Node server or worker on the host; queues run via cron `schedule:run`.
- Database: SQLite (`backend/database/database.sqlite`, WAL mode), user's choice for easy shared hosting. Write migrations that also run on MySQL/MariaDB so a later switch stays possible (an empty `contactfoot` MariaDB database also exists in XAMPP).
- Deploy: `deploy/make-release.ps1` builds `releases/contactfoot-<date>.tar.gz` (code + built assets + no-dev vendor). It must never include `.env`, `*.sqlite` or `storage/` files: the user extracts it over the live site, so shipping the db would wipe live data. Server then runs `php artisan migrate --force` and `php artisan optimize:clear`.
- Video: Cloudflare Stream (direct upload from phone), as in the spec.

## Working rules (from the owner)
- `notes/questions.md`: only **pending** questions and tasks for the owner (mention each in chat). Each question has a **Suggestion:** (Claude's best option) and an empty `Answer:` line below. Mark blocking ones. When answered (or no longer needed), move it to `notes/decisions.md` with the answer and date; questions sent to the client go there under "Asked to the client" with what agents do meanwhile. **Agents must read `notes/decisions.md`** before starting a task. Questions for the **client**: also give them to the owner in chat as a ready-to-forward message. **Few client questions** (owner, 2026-12-22): first answer from the documents (spec PDF, prototype, client letter in `requirements.md`) and record the decision in `decisions.md`; ask the client only when the documents say nothing and no safe default exists (e.g. money figures, accounts, legal texts).
- `notes/work_done.md`: the full task list. Mark tasks `[x]` with the date when done, `[~]` when in progress; add new tasks when scope grows. No testing items here.
- `notes/resume_notes.md`: when work stops (end of day, session limit near, user stops agents), add an entry on top: where we stopped, what is half-done, what to do first, time estimate.
- `notes/test.md`: after **every** finished task, run a tester (a separate agent) that tests the task **and the linked features the change could affect** (use the map in test.md). Bugs go in test.md; log each test run there. The tester may fix **minor** bugs itself (rules in test.md), but never files or features a working agent is busy with: check "Agents working now" at the top of work_done.md first and list its own fix there while working.
- `notes/tasks_done_today.md`: **only** features added to the website/app, written for the client, under today's date (newest day first). No tests, notes, tools, release scripts or agent tracking. Write exact page names in quotes (e.g. "My posted offers" page). Under each day, add a short "To test today's pages" with only the few logins needed for that day's new pages (the full login list is under 2026-12-14). Agents run in **two streams** (owner, 2026-12-22; before that one at a time), each one task at a time with testing after each task: stream A works in this folder; stream B works only in its own git worktree `E:\Projects\contactfoot-b` (branch `stream-b`, its own disposable DB copy) and never edits files in `E:\Projects\contactfoot`; the main session merges `stream-b` into `main`, and after each merge a tester checks the merged `main` (both streams' new pages and the linked features they share: menu, translations, routes, demo data); this can be the next stream A task's tester. Test depth per task (owner wants more pages per day, 2026-12-22): one tester (task + linked features + safety where relevant, about 45 minutes), a fixer, and a verifier only after major fixes; the XAMPP subfolder check and the full 8-language visual pass happen once before each tar. To avoid clashes, stream B uses bug numbers from B200, i18n spec numbers from 70, migration times `2026_12_DD_5xxxxx`, and local ports 85xx; only one agent at a time uses XAMPP Apache (lock file `E:\xampp\htdocs\ContactFoot.lock`). Track both streams in "Agents working now" at the top of `work_done.md`.
- `README.md` (root): keep current with logins and how to run/deploy. Add every new local test account (per role) to its Logins table. The GitHub repo is **public**: real passwords go only in `LOGINS.private.md` (git-ignored), never in README or any committed file.
- Windows: start the website with `composer run dev-win` (`dev` includes pail, which needs pcntl and fails on Windows).
- End of day: commit and push to github.com/webdev794/contactfoot (`main`).

## Deployment target
- Make a release tar **only at end of day or when the owner asks** — never after each task. Agents must not leave test tars in `releases/` (test in a scratch clone).
- Making a tar (owner's checklist, 2026-12-15): rebuild first; base = commit in `releases/last-release.json`; list changed files (always the whole `public/build`); never ship secrets (.env, keys), databases, uploads/storage, backups, logs, test tools or unfinished work; check the list (no secrets/db/backups, every file exists, note migrations/config changes needing follow-up commands); **show the owner the list and wait for OK**; pack with live-layout paths; unpack into a temp folder and compare every file, then delete it; tell the owner location, file count, size, how to apply (extract in the site folder, delete-list, open /_deploy) and follow-up commands; log the tar + base commit; push with each tar. Never push or make a tar unless the owner asks. The main session does these checks **by hand** around `make-release.ps1` (no more script work). Also by hand: if only notes/README changed, make no tar (B21); when `public/build` ships, add old `public/build/assets/*` files and removed packages' `vendor/bin` leftovers to the delete list (B22).
- Our own **test server** for showing the client progress: **https://testcaresortwork.co.in/ContactFoot/** (LiteSpeed shared hosting, in a subfolder). The client's final domain comes later (`notes/requirements.md`). So: never hard-code internal links or request URLs starting with "/"; use Ziggy `route('name')` or `pagePath()` from nav.ts (made base-aware by the subfolder task). Release builds set `ASSET_URL=/ContactFoot`.

## Safety with the owner's data (owner, 2026-12-21)
- Before anything that deletes or overwrites a database or other data file (migrate, seed, restore, copy over), first copy it to `E:\Projects\contactfoot-db-backups\` (outside the repo and outside temp folders), with the date in the name.
- Agents never pass the real `backend/database/database.sqlite` path to any script as an output/target, and read any script fully before running it (never reuse another agent's scratch scripts unread). Copies: `VACUUM INTO` a new file in the scratchpad, read-only source.
- Never use `php artisan serve` to test against a copy: it drops env vars such as `DB_DATABASE` and falls back to the `.env` database (in this folder, the owner's real DB). Use `php -S` with `DB_DATABASE` set to your copy (best: a router script that refuses any DB outside your scratchpad) and check which DB it really uses. Artisan commands that write data (migrate, seed, `demo:refresh-dates`, tinker) only with `DB_DATABASE` pointing at your copy. `php artisan test` is safe (in-memory DB).
- Stream A agents: a shell may start in stream B's folder `E:\Projects\contactfoot-b`; always change to `E:\Projects\contactfoot` first and use absolute paths.
- The two streams never overlap files (owner, 2026-12-23), and each works on its own task, never both on one page. Stream A uses `E:\Projects\contactfoot` and the test copy `E:\Projects\contactfoot-test-a`. Stream B uses `E:\Projects\contactfoot-b` and the test copy `E:\Projects\contactfoot-test-b`. The scratchpad folder is shared, so each agent keeps all its scratch files (DB copies, routers, scripts, screenshots, browser profiles) in one subfolder named `a-<task>` (stream A) or `b-<task>` (stream B). Ports: stream A servers 8100–8499 and headless-browser debugging 9300–9399; stream B servers 8500–8599 and debugging 9500–9599. Only the main session merges the streams.

## Data rules every page must follow
- Public lists/pages of offers must use `Offer::publiclyVisible()` (or `isPubliclyVisible()`); media shown to anyone but the owner must use `Media::publiclyVisible()` / policies. Never mass-update `offers.status` or `media.visibility` (query-builder updates skip the safety rules).
- Applications go through `Application::submit()`; publishing through `Offer` model methods; admin actions through the model methods that write `audit_log`.
- Codes (countries, positions, offer types…) come from `packages/shared/src/codes/*.json` and are translated in the UI; use `App\Services\Codes` for validation.

## Environment (Windows, everything on E:)
- Run `. .\dev-shell.ps1` first: system PATH has old PHP 8.2 (C:\xampp, D:\xamp) and Node 16 that win over the E: copies.
- PHP 8.4: `E:\xampp\php\php.exe` · Node 24: `E:\tools\node24` · Composer: `E:\tools\composer`.
- Web dev: `cd backend; composer run dev` (or `php artisan serve` + `npm run dev`). App dev: `cd mobile; npx expo start`.
