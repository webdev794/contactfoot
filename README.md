# Contactfoot

## 🌐 Test server (to show the client)

**https://testcaresortwork.co.in/ContactFoot/** — same demo data and same test logins as on this PC (see the table below; password for all: `password`).

| What | Where |
|---|---|
| Website | https://testcaresortwork.co.in/ContactFoot/ |
| Update page (run after every upload) | https://testcaresortwork.co.in/ContactFoot/_deploy |
| Update-page token (`DEPLOY_TOKEN`) | in `LOGINS.private.md` and in the server's `.env` — never in this file (the GitHub repo is public) |
| Server settings file | `releases\testserver.env` on this PC, uploaded as `ContactFoot/.env` |
| Upload steps | section 3 below |

### Admin login (test server and this PC)

| Email | Password | What it opens |
|---|---|---|
| **admin@example.com** | `password` | Admin account: the **Administration** menu (Verifications: clubs and academies, agent / coach licences, photographer / sponsor profiles; Reports: what members reported, to decide; Guardian links: links on hold; Sponsor texts: new sponsor texts to approve or refuse; Accounts: find, suspend or reactivate members; News and Scores: write the articles and enter the matches of Football › News and scores). Sign in with **Sign in** at top right. |

Player login for a quick check: **test@example.com** / `password` (bell shows 4). All other test logins are in the table further down.

Hosting/cPanel, domain and other real logins: keep them only in `LOGINS.private.md` (on this PC, never uploaded to GitHub).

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
| test@example.com | Player | Yaya Kouamé: notifications, saved offer, 2 applications, demo conversations in Messages (agent, club, photographer; he reported the photographer's quote: a case on Administration › Reports) |
| coach@example.com | Coach | Coach account |
| salma.benjelloun@example.com | Coach | Salma Benjelloun: coaches in women's football (My passport), listed on Network › Coaches and Football › Women's football |
| club@example.com | Club | Verified club FC Rivière-Nord, with applicants: My space › My posted offers (post, close/reopen, applicants); Network › For clubs (talent search, shortlist, scouting notes, academy, one trial invitation sent); Data › Compare players (shortlist Aïcha Koné, Grace Wanjiru and Yaya Kouamé first; Grace's contract confirmed, Yaya's, Aïcha's and Youssef El Idrissi's "Not confirmed by the club"); Data › Free agents (8 confirmed free agents / expiring contracts; Contract confirmations: Jean Mukendi waiting) |
| newclub@example.com | Club | Club still waiting for verification (Étoile de Kribi: verify or refuse it on Administration › Verifications; the result shows in its bell and on My posted offers) |
| academy@example.com | Academy | Académie Horizon |
| agent@example.com | Agent | Agent account (Karim Benali, licence DEMO-0001: its check is on Administration › Verifications) |
| scout@example.com | Scout | Scout account (site opens in German) |
| photographer@example.com | Photographer | Studio Lagune Sport on Network › Photographers: edit the profile, Photographer Pro request (no payment); receives Yaya's booking request in Messages (site opens in English). Other demo photographers: moussa.films@, douala.pix@, kofi.lens@, lagos.pitch@, atlas.vision@ |
| sponsor@example.com | Sponsor | Sahel Telecom on Network › Sponsors: edit the programme, ask for a pack (no payment), sees 2 applications (Yaya, and Akosua Mensah for her child) with a Message button; its new text ("Hurry: only 50 bundles left…") waits for review by Contactfoot (players still see the approved one). Other demo sponsors: atlas.sportswear@, club100.diaspora@ |
| admin@example.com | Admin | Sees the **Administration** menu: Verifications (Étoile de Kribi, Karim Benali's and the coaches' licences, the demo photographers and sponsors are waiting), Reports (Samuel Owusu's anonymous Protect report, Awa Diallo's In progress, Lakeshore United's "Goalkeeper camp", Yaya's conversation with the photographer, Académie Horizon's Community post, Golden Coast Academy's hidden offer), Guardian links (Fatou Ndiaye – Ibou Ndiaye on hold), Sponsor texts (Sahel Telecom's new text waiting), Accounts, News (the six example articles) and Scores (the four example matches) |
| minor@example.com | Player, 16 | Under 18 without guardian: can't apply; has asked parent@example.com (waiting) in My passport › "Parent or guardian" |
| ward@example.com | Player, 15 | Under 18 with a guardian: can send the Académie Horizon virtual trial (demo offers start at 16) |
| guardian@example.com | Guardian | Guardian of ward@example.com; reads the ward's conversation with FC Rivière-Nord in Messages; My passport › "Parent or guardian" shows the link (end it from there) |
| parent@example.com | Guardian (waiting) | Aminata Sow: minor@example.com asked her to be his guardian; bell, Home step and My passport › "Parent or guardian" to accept or decline |
| fatou.ndiaye@example.com | Player, 15 | Fatou Ndiaye: reported her guardian link ("it is not my father"): on hold in My passport › "Parent or guardian" until the team releases or ends it on Administration › Guardian links (she gets a bell) |
| ibou.ndiaye@example.com | Guardian (on hold) | Ibou Ndiaye: Fatou's link, on hold after her report; gets a bell when the team decides |
| awa.diallo@example.com | Player, 20 | Applied to the FC Rivière-Nord offer: gets a bell when club@ changes her application's status (also samuel.owusu@, chinedu.okafor@, ousmane.camara@: the other demo applicants) |
| youssef.elidrissi@example.com | Player, 20 | Invited to a trial by FC Rivière-Nord (Network › For clubs): sees it in Messages. Other talent-search demo players: aicha.kone@, grace.wanjiru@, jean.mukendi@, karim.haddad@, lungile.dlamini@, tendai.moyo@ |

Other things to try: the language picker (top right; Arabic switches to right-to-left), the menus, and **Create my account** in the sign-in window.
Pages not built yet show "Coming soon".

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
Reset all demo data at any time: `php artisan migrate:fresh --seed` (inside `backend`). Demo deadlines expired? `php artisan demo:refresh-dates` moves them months ahead again, keeping everything else.

### Real logins (hosting, live admin, Cloudflare, stores…)
**Never write real passwords in this README:** the GitHub repo is public.
Keep them in `LOGINS.private.md` in the project folder. Git ignores that file, so it stays on your PC only.

| Service | What it's for | Where the login is |
|---|---|---|
| GitHub (webdev794) | Code: github.com/webdev794/contactfoot | Your GitHub account |
| Shared host / cPanel | Live website | `LOGINS.private.md` (when set up) |
| Expo, Cloudflare, Firebase, Google Play, Apple | See `notes/decisions.md` Q7 | `LOGINS.private.md` (when created) |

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
- **Which server the app talks to:** by default the test server `https://testcaresortwork.co.in/ContactFoot` (its JSON API is under `/api/v1`). To use your local website instead, start it first, then in `mobile`: `$env:EXPO_PUBLIC_API_URL='http://127.0.0.1:8000'; npx expo start` (or put `EXPO_PUBLIC_API_URL=...` in `mobile\.env.local`). On a phone use the PC's Wi-Fi address instead of 127.0.0.1.
- **Checks:** `npx tsc --noEmit` in `mobile` (type check).
- **New-version notice (APK shared as a file):** when you share a new APK, raise `"version"` in `mobile/app.json` (e.g. `1.1.0`) before the build, put the APK online (e.g. `public/downloads/contactfoot-1.1.0.apk` on the server), then in the server's `.env` set `APP_LATEST_VERSION=1.1.0` and `APP_DOWNLOAD_URL=https://testcaresortwork.co.in/ContactFoot/downloads/contactfoot-1.1.0.apk` and run `php artisan config:clear` (or open `/_deploy`). Phones with an older app then see "A new version of the app is available" on Home with a **Download** button (opens the phone's browser); "Not now" hides it until the next version. Leave both empty for no notice. Upload the APK by hand; do not commit it to git.

### See the website as the phone app shows it (app mode)
The app shows the website's pages inside the app, without the website's header and footer (the app has its own tabs, menu, language picker and bell). A page is in **app mode** when the browser's User-Agent contains `ContactfootApp/1`. To see it in a desktop browser (Chrome or Edge):
1. Open the website, press `F12`, then `Ctrl+Shift+M` (device toolbar) and choose a phone size (e.g. 390 px wide).
2. Menu `⋮` (top right of the developer tools) › **More tools › Network conditions** › **User agent**: untick "Use browser default" and type e.g. `Mozilla/5.0 (Linux; Android 14) Mobile ContactfootApp/1`.
3. Reload the page. Add `?lang=ar` (or `fr`, `en`, `es`, `pt`, `de`, `ru`, `zh`) to an address to switch the language, as the app does.

The session remembers app mode: after removing the User-Agent, sign out (or open a private window) to see the normal website again. `/app/badge` gives the app's bell and Messages numbers; `/app/notifications` is the bell's list as a page.

### Useful commands (inside `backend`)
| Command | What it does |
|---|---|
| `php artisan migrate` | Add new tables/columns after pulling new code |
| `php artisan migrate:fresh --seed` | Wipe the local database and recreate it with test accounts |
| `php artisan test` | Run the automated tests |
| `npm run build` | Build the website's pages for release |

---

## 3. Put the website live (shared hosting)

Our test server: **https://testcaresortwork.co.in/ContactFoot/** (the site lives in the `ContactFoot` folder).

### Make the files (on this PC)
```powershell
cd E:\Projects\contactfoot
. .\dev-shell.ps1
.\deploy\make-release.ps1                 # UPDATE: only files changed since the last release -> releases\contactfoot-<stamp>-update.tar.gz
.\deploy\make-release.ps1 -Full           # FULL: the whole site -> releases\contactfoot-<stamp>-full.tar.gz
.\deploy\make-first-deploy-db.ps1         # FIRST upload only: demo database -> releases\contactfoot-first-db-<date>.tar.gz
```
Commit everything first: the script refuses to run with uncommitted changes. The last release made (commit + date) is kept in `releases\last-release.json` (all releases in `releases\history.json`); an update tar holds only the files changed since that commit. How to apply it and the files to delete on the server (if any) are saved next to it in `releases\` (`contactfoot-<stamp>-README.txt`, `contactfoot-<stamp>-DELETE.txt`), not inside it. New JS/CSS (`public/build`) only when frontend files changed, `vendor/` only when composer files changed. Upload every update tar in order; if one was never uploaded, use `-Full` or `-Since <commit the server has>`.
Releases are built for the `/ContactFoot` folder. For a site at the domain root use `-AssetUrl ''`.
The tar never contains `.env` or the database, so live data is safe.

### First upload (once)
1. In the hosting file manager open the empty `ContactFoot` folder. Upload the **full** release tar (`make-release.ps1 -Full`) and extract it **there** (you should see `app`, `public`, `vendor`, `artisan`, `.htaccess` directly inside `ContactFoot`). You can delete the tar.
2. Upload `contactfoot-first-db-<date>.tar.gz` to the same folder and extract it (adds `database/database.sqlite` with the demo data). Delete the tar. **Never do this again** — it would replace the live data.
3. Copy `deploy\env.testserver.example`, fill in:
   - `APP_KEY`: run `php artisan key:generate --show` in `backend` on this PC and paste the result.
   - `DEPLOY_TOKEN`: a long random secret (at least 32 characters; a one-line command to make one is in the file). Keep it in `LOGINS.private.md`, not in git.
   Save it as `.env` and upload it into `ContactFoot` (next to `artisan`).
4. Make `storage/`, `bootstrap/cache/`, `database/` and `database/database.sqlite` writable (folders 755, files 644 usually work).
5. Open **https://testcaresortwork.co.in/ContactFoot/_deploy**, paste the token, press **Run update steps**. All steps should say OK (`storage:link` may fail if the host blocks links — harmless for now).
6. Open the site, sign in with test@example.com / password. Check that `/ContactFoot/.env` and `/ContactFoot/build/` show an error page, not files.

### Every later update
1. `.\deploy\make-release.ps1` (not the first-db script). It prints the files to delete, if any.
2. Upload the tar into `ContactFoot` and extract it there: it overwrites the old files (your `.env`, database and uploads stay).
3. Only if the script listed files to delete: delete them on the server (the list is also in `releases\contactfoot-<stamp>-DELETE.txt`). Old files that nothing loads, such as old `public/build` files, can stay.
4. Open `/ContactFoot/_deploy`, paste the token, press the button. (With SSH instead: `php artisan migrate --force` then `php artisan optimize:clear`.)

**Cron job (once, on the client's hosting when the site goes live; not on our test server):** the trial day reminders (a bell the day before each event) and the scholarship deadline reminders (a bell a week before the deadline of a scholarship a member tracks) are sent by Laravel's scheduler. Our test server has no cron job (owner, 2026-12-28), so it sends no reminders; the client's hosting gets one at launch (`notes/requirements.md`, section 1). Add a cron job that runs every minute (or at least every hour): `cd /path/to/ContactFoot && php artisan schedule:run >> /dev/null 2>&1`. Without it nothing breaks, but no reminders are sent. Safe to run often: a registration or a tracked scholarship is never reminded twice. By hand: `php artisan trial-days:remind` and `php artisan scholarships:remind`.

**Keep the demo data fresh (test server only):** demo offers, virtual trials and scholarships have deadlines a few months ahead. On `/_deploy`, tick **"Also add the demo data"** before pressing the button: after `db:seed` it runs `demo:refresh-dates`, which moves the deadlines of the demo rows (only those the demo seeder made, never offers posted on the site or real clubs) back to 6–12 months ahead and puts the expired demo offers back on the board. Hidden, removed or reported offers stay as they are. Safe to tick on every update; it never runs on a live site (`APP_ENV=production`). With SSH: `php artisan demo:refresh-dates`. On this PC too: `php artisan demo:refresh-dates` (inside `backend`).

The first page load after an update can take a few seconds while caches warm up.

**How it works:** the root `.htaccess` sends every request into `public/` and blocks `.env`, the database and other private files. The `_deploy` page is switched off while `DEPLOY_TOKEN` is empty.
**Coding rule:** never write a link or request URL starting with "/"; use `appUrl('/path')` or `pagePath(id)` from `@/lib/site`, or `route('name')`. ESLint fails on hard-coded root URLs.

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
| `notes/questions.md` | Pending questions and tasks for the owner (with suggestions) |
| `notes/decisions.md` | Answered questions and decisions |
| `notes/requirements.md` | Information and accounts needed from the client (to send to the client) |
| `notes/resume_notes.md` | Where to continue after a break |
| `notes/test.md` | Bugs and test runs |
