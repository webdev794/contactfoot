# Work done and pending

All project tasks from the spec (`E:\Projects\claude\docs\Contactfoot web and app technical plan and spec.pdf`), adapted to our stack (Laravel + Inertia + React web, Expo app, SQLite).
Testing is tracked in `test.md`, not here.

`[x]` done · `[~]` in progress · `[ ]` pending — add the date when a task is finished.

---

## 0. Setup
- [x] Tools on E: — XAMPP PHP 8.4, Node 24, Composer (2026-12-11)
- [x] Laravel 12 + Inertia + React + TS starter kit in `backend/` (2026-12-11)
- [x] Expo SDK 58 app in `mobile/` (2026-12-11)
- [x] `packages/shared` folder with first code lists (2026-12-11)
- [x] SQLite database with WAL mode (2026-12-11)
- [x] Release tar script `deploy/make-release.ps1` (2026-12-11)
- [x] Git repo, pushed to GitHub (2026-12-11)
- [x] Notes files: questions, resume notes, work done, test log (2026-12-11)
- [ ] Wire `packages/shared` into web and app
- [ ] Sanctum API tokens for the app
- [ ] Translation setup (fr/en) shared by web and app
- [ ] Brand: colours, fonts, logo from the prototype into web (Tailwind) and app theme
- [ ] Automated checks before each push (PHP tests, web build, app type-check)
- [ ] Error tracking (choose service)

## Phase 1 — Core marketplace (version 1, launch gate)

### Weeks 1–2: design and data model
- [ ] Screen designs for web and mobile from the prototype
- [ ] Migrations + models for the 14 tables: users (role, phone, language, status), player_profiles, coach_profiles, career_entries, guardians, clubs, club_documents, media, offers, saved_offers, applications, notifications, reports, audit_log
- [ ] Code lists: countries, positions, offer types, statuses (stored as codes, translated in apps)
- [ ] Access policies per role (Laravel policies replace row-level security)

### Weeks 3–6: accounts, passport, career, media
- [ ] Sign-up / sign-in (method per Q2) on web and app; role choice
- [ ] Guardian link for under-18s (age from date of birth, never an editable age)
- [ ] Player passport: identity, position, foot, height, origin, second nationality, residence, bio
- [ ] Coach passport: licence (admin-checked), speciality, languages, availability
- [ ] Completeness score that updates live
- [ ] Career entries with verification level (declared / trial day / club confirmed)
- [ ] Video upload to Cloudflare Stream: MP4/MOV up to 500 MB, progress, resumable
- [ ] Photo upload to private storage with short-lived links
- [ ] Media visibility: public / verified clubs only; minors' media never public
- [ ] Public shareable player card (web page, only public items)
- [ ] Data saver: low quality video, load on tap

### Weeks 7–10: offers and applications
- [ ] Offers board: trials, pro contracts, academy places, coaching jobs
- [ ] Filters: role, position, type, continent, country, saved only
- [ ] Rule-based match score (in `packages/shared`) and ranking
- [ ] Saved offers
- [ ] Apply with message + attached video; one application per offer
- [ ] Under-18 without guardian: apply disabled with explanation
- [ ] Status pipeline: sent → seen → trial offered → contract / declined, with history
- [ ] "My applications" tracker
- [ ] Notifications: in-app list, push (Expo/FCM/APNs), email
- [ ] Offline cache: offers list, saved offers, own passport; queued uploads/applications

### Weeks 11–12: clubs, admin, reporting
- [ ] Club sign-up with federation proof documents
- [ ] "Pending verification" state until approved
- [ ] Club dashboard: post offer (free-trial declaration + deadline required), manage offers
- [ ] Applicant list: watch videos, change status; replies to minors go to guardian
- [ ] Report button on any offer/profile (2 taps, anonymous option, rate-limited)
- [ ] Admin console: club verification queue, report queue, remove offer, suspend account, enter curated offers
- [ ] Admin two-factor sign-in
- [ ] Audit log of every admin action
- [ ] Account: copy my data, erase my data
- [ ] Home dashboard: greeting, counters, recommended offers, next steps

### Weeks 13–16: beta and launch
- [ ] Closed beta with real players and clubs
- [ ] Performance: offers board < 3 s on 3G; app download < 30 MB; Android 8+, 2 GB RAM
- [ ] Accessibility: 44 px targets, contrast, screen-reader labels, font scaling
- [ ] Privacy policy, terms (lawyer), store listings
- [ ] Google Play and App Store review
- [ ] Live deploy on shared hosting
- [ ] (Business, not code) Recruit and verify first clubs, enter curated offers — from week 1

## Phase 2 — Network and trust
- [ ] Messages (protected inbox)
- [ ] Licensed agents directory with FIFA licence check
- [ ] Coaches directory
- [ ] Club talent search, shortlists, trial invitations, scouting notes, academy tracker
- [ ] Trial days (verified events, paid "guaranteed" events blocked)
- [ ] Free agents list
- [ ] Protect: offer checker, agent licence lookup, "my reports"

## Phase 3 — Payments
- [ ] Subscription plans (Player Pro, Coach Pro, Club/Agent), monthly/yearly
- [ ] Mobile money (CinetPay + second provider for Ghana, Nigeria, Kenya, Morocco)
- [ ] Referral codes, gifted plans
- [ ] Photographers directory and booking
- [ ] Sponsors

## Phase 4 — AI and video
- [ ] AI scouting agent (collects offers from the web)
- [ ] AI video analysis and player ratings (research task first)
- [ ] Video studio (tagging, highlights)
- [ ] Virtual trials
- [ ] AI assistant
- [ ] Estimated value
- [ ] Compare players

## Phase 5 — Content and tools
- [ ] Training lessons with quizzes and badge
- [ ] Scholarships (US/Canada) with tracker
- [ ] Community (posts, likes, moderation)
- [ ] Women's football hub
- [ ] News and scores
- [ ] Compare offers
- [ ] FIFA training rewards calculator
- [ ] Six more languages after native review (es, pt, de, ru, zh, ar + right-to-left)
