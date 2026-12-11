# Contactfoot

Marketplace connecting African football players and coaches with verified clubs, safely.
Spec: `E:\Projects\claude\docs\Contactfoot web and app technical plan and spec.pdf` (version 1 = core marketplace, 7 pages, French + English).
The prototype (claude.ai artifact BuwehYBcuJWNV5ETdfR3MH) is the design reference only, not code to reuse.

## Layout
- `backend/` – Laravel 12 + Inertia + React + TypeScript + Tailwind (website, club dashboard, admin console) and the JSON API for the app (Sanctum, to add).
- `mobile/` – Expo SDK 58 (React Native 0.88, Expo Router). See `mobile/AGENTS.md`: always `npx expo install`, check versioned Expo docs.
- `packages/shared/` – TS code shared by both: code lists, types, translations, match-score rules. Not wired into either app yet.

## Stack decisions (deviates from the PDF)
- Laravel replaces Supabase; access rules live in Laravel policies, not Postgres row-level security.
- Web is Laravel + Inertia, not Next.js, so the whole website can run on **shared hosting** (user requirement). Do not add anything that needs a long-running Node server or worker on the host; queues run via cron `schedule:run`.
- Database: SQLite (`backend/database/database.sqlite`, WAL mode), user's choice for easy shared hosting. Write migrations that also run on MySQL/MariaDB so a later switch stays possible (an empty `contactfoot` MariaDB database also exists in XAMPP).
- Deploy: `deploy/make-release.ps1` builds `releases/contactfoot-<date>.tar.gz` (code + built assets + no-dev vendor). It must never include `.env`, `*.sqlite` or `storage/` files: the user extracts it over the live site, so shipping the db would wipe live data. Server then runs `php artisan migrate --force` and `php artisan optimize:clear`.
- Video: Cloudflare Stream (direct upload from phone), as in the spec.

## Working rules (from the owner)
- `notes/questions.md`: write every question or requirement for the owner there (and mention it in chat). Mark blocking ones.
- `notes/work_done.md`: the full task list. Mark tasks `[x]` with the date when done, `[~]` when in progress; add new tasks when scope grows. No testing items here.
- `notes/resume_notes.md`: when work stops (end of day, session limit near, user stops agents), add an entry on top: where we stopped, what is half-done, what to do first, time estimate.
- `notes/test.md`: after **every** finished task, run a tester (a separate agent) that tests the task **and the linked features the change could affect** (use the map in test.md). Bugs go in test.md; log each test run there. The tester may fix **minor** bugs itself (rules in test.md), but never files or features a working agent is busy with: check "Agents working now" in tasks_done_today.md first and list its own fix there while working.
- `notes/tasks_done_today.md`: update **every time a task is assigned or finished**. Top: tasks finished, under a heading with today's date (newest day first), written so the owner can pass them to the client. Bottom, below a `---` line: "Agents working now", one line per running agent and its task; remove it when done.
- `README.md` (root): keep current with logins and how to run/deploy. Add every new local test account (per role) to its Logins table. The GitHub repo is **public**: real passwords go only in `LOGINS.private.md` (git-ignored), never in README or any committed file.
- Windows: start the website with `composer run dev-win` (`dev` includes pail, which needs pcntl and fails on Windows).
- End of day: commit and push to github.com/webdev794/contactfoot (`main`).

## Environment (Windows, everything on E:)
- Run `. .\dev-shell.ps1` first: system PATH has old PHP 8.2 (C:\xampp, D:\xamp) and Node 16 that win over the E: copies.
- PHP 8.4: `E:\xampp\php\php.exe` · Node 24: `E:\tools\node24` · Composer: `E:\tools\composer`.
- Web dev: `cd backend; composer run dev` (or `php artisan serve` + `npm run dev`). App dev: `cd mobile; npx expo start`.
