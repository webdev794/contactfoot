# Contactfoot

Website and Android/iPhone app that help African football players and coaches reach verified clubs safely: no paid trials, verified clubs only, and guardian protection for under-18s.

| Folder | What it is |
|---|---|
| `backend/` | Laravel 12 + Inertia + React: website, club dashboard, admin console, and the API for the app |
| `mobile/` | Expo (React Native) app for Android and iPhone |
| `packages/shared/` | TypeScript code used by both the website and the app |
| `deploy/` | Release script for shared hosting |
| `notes/` | Project tracking (see the end of this file) |

---

## 1. Logins

### Local test accounts (your PC only)
Created by `php artisan db:seed`. They never exist on the live site.

| Role | Email | Password | Where |
|---|---|---|---|
| Test user | test@example.com | password | http://127.0.0.1:8000/login |

Player, coach, club and admin test accounts will be added here when roles are built (Phase 1, weeks 1–2).

### Real logins (hosting, live admin, Cloudflare, stores…)
**Never write real passwords in this README:** the GitHub repo is public.
Keep them in `LOGINS.private.md` in the project folder. Git ignores that file, so it stays on your PC only.

| Service | What it's for | Where the login is |
|---|---|---|
| GitHub (webdev794) | Code: github.com/webdev794/contactfoot | Your GitHub account |
| Shared host / cPanel | Live website | `LOGINS.private.md` (when set up) |
| Expo, Cloudflare, Firebase, Google Play, Apple | See `notes/questions.md` Q7 | `LOGINS.private.md` (when created) |

---

## 2. Run the project on your PC

### One-time setup (already done on this PC)
Tools on E: — XAMPP with PHP 8.4 (`E:\xampp`), Node 24 (`E:\tools\node24`), Composer (`E:\tools\composer`).
On a new PC, after cloning (install the same tools on E: first, or edit the paths in `dev-shell.ps1`):
```powershell
cd E:\Projects\contactfoot
. .\dev-shell.ps1          # always first, so PHP 8.4 / Node 24 are used
cd backend
composer install
npm install
copy .env.example .env
php artisan key:generate
New-Item database\database.sqlite -ItemType File
php artisan migrate --seed
cd ..\mobile
npm install
```

### Every time
Open a terminal (VS Code: Terminal → New Terminal) and load the E: tools first:
```powershell
cd E:\Projects\contactfoot
. .\dev-shell.ps1
```
This is needed because older PHP and Node on C:/D: come first on the Windows PATH.

### Website
```powershell
cd backend
composer run dev-win
```
Open **http://127.0.0.1:8000** and sign in with the test account above. Stop with `Ctrl+C`.
This starts the web server, the background job worker and live page reloading. (`composer run dev` is the Mac/Linux version; its log viewer doesn't work on Windows.)

No XAMPP Apache or MySQL is needed: the database is the file `backend\database\database.sqlite`.

### Phone app
In a **second** terminal (run `. .\dev-shell.ps1` there too):
```powershell
cd mobile
npx expo start
```
- **On your phone:** install **Expo Go** from Play Store / App Store, connect to the same Wi-Fi as the PC, scan the QR code.
- **In the browser:** press `w`.
- **Android emulator:** press `a` (needs Android Studio).

### Useful commands (inside `backend`)
| Command | What it does |
|---|---|
| `php artisan migrate` | Add new tables/columns after pulling new code |
| `php artisan migrate:fresh --seed` | Wipe the local database and recreate it with test accounts |
| `php artisan test` | Run the automated tests |
| `npm run build` | Build the website's pages for release |

---

## 3. Put the website live (shared hosting)

```powershell
cd E:\Projects\contactfoot
.\deploy\make-release.ps1
```
Upload `releases\contactfoot-<date>.tar.gz` to the project folder on the host, extract it, then run there:
```
php artisan migrate --force
php artisan optimize:clear
```
The tar never contains `.env` or the database, so live users' data is safe.

**First deploy only:** create `.env` from `.env.example` (set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://your-domain`), create an empty `database/database.sqlite`, run `php artisan key:generate`, and point the domain's web root to the `public` folder.

---

## 4. Project notes

| File | Purpose |
|---|---|
| `notes/tasks_done_today.md` | Tasks done each day (for the client) and agents working now |
| `notes/work_done.md` | Full task list: done and pending |
| `notes/questions.md` | Questions and requirements for the owner |
| `notes/resume_notes.md` | Where to continue after a break |
| `notes/test.md` | Bugs and test runs |
