# Contactfoot

## ▶ Quick start: open the website on this PC

The website only works while its server is running. Each time:

1. In VS Code, open a terminal: menu **Terminal → New Terminal**.
2. Paste these lines and press Enter:
   ```powershell
   cd E:\Projects\contactfoot
   . .\dev-shell.ps1
   cd backend
   composer run preview
   ```
3. Wait until you see `Server running on [http://127.0.0.1:8000]` (about 30 seconds: it prepares the pages first).
4. Open **http://127.0.0.1:8000** in your browser.
5. Keep that terminal open while you test. To stop the website, click in the terminal and press `Ctrl + C`.

- Run **only one copy** at a time. If a terminal already runs it, use that one: two copies on the same port make pages hang.
- `composer run preview` is for checking the site, and its pages load fast. Developers changing code use `composer run dev-win` instead: changes appear instantly, but the first page load can take 10–20 seconds.
- You don't need XAMPP for this.

### Test logins (password for all: `password`)

Click **Sign in** (top right), then enter the email and `password`.

| Email | Account type | Good for testing |
|---|---|---|
| test@example.com | Player | Yaya Kouamé: notifications (bell shows 4), saved offer, 2 applications |
| coach@example.com | Coach | Coach account |
| club@example.com | Club | Verified club FC Rivière-Nord, with applicants |
| newclub@example.com | Club | Club still waiting for verification |
| academy@example.com | Academy | Académie Horizon |
| agent@example.com | Agent | Agent account |
| scout@example.com | Scout | Scout account (site opens in German) |
| photographer@example.com | Photographer | Photographer account (site opens in English) |
| sponsor@example.com | Sponsor | Sponsor account |
| admin@example.com | Admin | Sees the **Administration** menu |
| minor@example.com | Player, 16 | Under 18 without guardian: can't apply |
| ward@example.com | Player, 15 | Under 18 with a guardian: can apply |
| guardian@example.com | Guardian | Guardian of ward@example.com |

Other things to try: the language picker (top right; Arabic switches to right-to-left), the menus, and **Create my account** in the sign-in window.
Pages not built yet show "Coming soon". Numbers on the Home page show 0 until the offers are connected (next task).

---

Website and Android/iPhone app that help African football players and coaches reach verified clubs safely: no paid trials, verified clubs only, and guardian protection for under-18s.

| Folder | What it is |
|---|---|
| `backend/` | Laravel 12 + Inertia + React: website, club dashboard, admin console, and the API for the app |
| `mobile/` | Expo (React Native) app for Android and iPhone |
| `packages/shared/` | TypeScript code used by both the website and the app |
| `deploy/` | Release script for shared hosting |
| `notes/` | Project tracking (see the end of this file) |

---

## Links

| What | Where |
|---|---|
| Client's demo (prototype, design reference) | https://claude.ai/artifact/BuwehYBcuJWNV5ETdfR3MH (no login needed) · saved copy: `E:\Projects\claude\docs\prototype\contactfoot-prototype-2026-12-14.html` |
| Screenshots of every demo page and popup | `page screenshots/` (named `menu_submenu.png`) |
| Technical plan (PDF) | `E:\Projects\claude\docs\Contactfoot web and app technical plan and spec.pdf` |
| Code | https://github.com/webdev794/contactfoot (public) |
| Local website (when running) | http://127.0.0.1:8000 |
| Live website | not yet (domain and hosting: see `notes/requirements.md`) |

## 1. Logins

### Local test accounts (your PC only)
See **Test logins** at the top of this file. They never exist on the live site.
Reset all demo data at any time: `php artisan migrate:fresh --seed` (inside `backend`).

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

## 4. Defaults taken from the demo (change on request)

The owner asked to build everything like the client's prototype. Where the client hasn't given details yet, these are used:

| Topic | Default |
|---|---|
| Countries | As in the prototype (all countries; United Kingdom as one country) |
| Account types | As in the prototype's "I am" list: Player, Coach, Club, Academy, Agent, Scout, Photographer, Sponsor; Admin for Contactfoot staff only |
| Who verifies clubs and handles reports | Any account with the Admin role. Local demo admin: admin@example.com / password. Real staff admin accounts are created when the client names the people. |
| App name, logo, colours, fonts | From the prototype ("Contactfoot"); store package ID `com.contactfoot.app` |
| Footer contact | Prototype placeholders until the client sends real ones (see `notes/requirements.md`) |
| Guardians | No separate account type (as in the prototype); a guardian's account is linked to the under-18 player |
| Pages | Every page and popup of the prototype |

Waiting for the client (domain, hosting, contact details, service accounts, legal texts): `notes/requirements.md`.

## 5. Project notes

| File | Purpose |
|---|---|
| `notes/tasks_done_today.md` | Tasks done each day (for the client) and agents working now |
| `notes/work_done.md` | Full task list: done and pending |
| `notes/questions.md` | Questions and requirements for the owner |
| `notes/requirements.md` | Information and accounts needed from the client (to send to the client) |
| `notes/resume_notes.md` | Where to continue after a break |
| `notes/test.md` | Bugs and test runs |
