# Work done and pending

All project tasks from the spec (`E:\Projects\claude\docs\Contactfoot web and app technical plan and spec.pdf`), adapted to our stack (Laravel + Inertia + React web, Expo app, SQLite).
Testing is tracked in `test.md`, not here.

`[x]` done · `[~]` in progress · `[ ]` pending — add the date when a task is finished.

---

## Agents working now (in series, one at a time, tester after each)

- Tar `contactfoot-2026-12-17_184615-update.tar.gz` (commit 1502160, since 350b1c2, 135 files, 583 KB) made 2026-12-17: extract in ContactFoot folder, nothing to delete, then `/_deploy` with "Also add the demo data" ticked (7 migrations below). Earlier: last tar (2026-12-16) is live on the test server. Earlier note: tar had a migration (`2026_12_16_100001_create_virtual_trials_tables`): run `/_deploy` (migrate). Also `2026_12_16_200001_create_training_lesson_completions_table`, `2026_12_16_300001_create_scholarships_tables`, `2026_12_16_400001_create_messages_tables`. Demo scholarships also via `db:seed`. Demo virtual trials on the test site: `db:seed` (test site only).
- Tar `contactfoot-2026-12-18_175822-update.tar.gz` (commit 6d82f50, since 1502160, 123 files, 636 KB) made 2026-12-18: extract in the ContactFoot folder, nothing to delete, then `/_deploy` with "Also add the demo data" ticked. It has migration `2026_12_18_100001_create_community_tables`, `2026_12_18_200001_keep_reported_community_posts_on_erase`, `2026_12_18_300001_create_sponsor_tables`, `2026_12_18_400001_add_for_user_id_to_sponsor_applications_table`, `2026_12_18_500001_create_guardian_invitations_table` → `/_deploy` with "Also add the demo data" ticked.
- (Done in the 2026-12-17 tar:) migration `2026_12_17_100001_add_seen_at_to_conversation_participants_table`, `2026_12_17_200001_add_subject_to_reports_table`, `2026_12_17_300001_create_agent_profiles_table`, `2026_12_17_400001_add_directory_fields_to_coach_profiles_table`, `2026_12_17_500001_create_club_recruiting_tables`, `2026_12_17_600001_add_message_id_to_trial_invitations_table`, `2026_12_17_700001_create_photographer_tables` → `/_deploy` with "Also add the demo data" ticked (also refreshes demo dates).
- [agent: tester] test Football › "Trial days" + B113 (e34c307) · started 2026-12-21. Owner's local DB backed up (contactfoot-db-backups/before-trialdays-2026-12-21.sqlite), migrated + seeded to 2026_12_21_200001. Next tar: migrations `2026_12_21_100001_create_news_and_scores_tables`, `2026_12_21_200001_create_trial_days_tables` + delete list for c3fe490's 5 files; `/_deploy` with demo box. Then "Women's football", Data (5), "Plans", "Administration".
- Queue: Network (4 more) → Football (3) → Data (5) → Plans → Administration; then the phone app. Check B29/B30 on the test server after the 2026-12-15 tar.

## Temporary wording and placeholders to return to (owner asked to keep this list, 2026-12-17)

These are honest "not yet" texts shown on the site. Each must be changed when the missing piece is built or arrives.
- [ ] "Licence declared, not checked" badges and the notes "Unless it is marked 'Licence checked by Contactfoot', Contactfoot has not checked it" (B65: true whether or not some licences were checked) — agents ("Licensed agents", "Contactfoot Protect" agent check) and coaches ("Coaches", "My passport" note "Clubs and players see 'Licence declared, not checked' next to your licence until Contactfoot has checked it", B68); Protect's agent check shows the same badge (B70 fixed). Return when: the Administration page can check licences (model methods exist for agents and coaches).
- [ ] Team contact details on "Contactfoot Protect" and the footer are the demo ones (`CONTACT_IS_DEMO` in `resources/js/lib/site.ts`). Return when: the client sends the real email/phone (`requirements.md` section 2).
- [ ] AI parts shown as "will come later": video scoring ("Virtual trials"), player ratings ("My passport"), AI video edit ("Video studio"), AI scout and assistant. Return when: the client answers `requirements.md` section 6 (AI account).
- [ ] Videos stored on our server instead of Cloudflare. Return when: the client's Cloudflare account exists (`requirements.md` section 3).
- [ ] Demo universities on "Scholarships" and demo offers/trials/conversations. Return when: real data exists; remove demo data before going live.
- [ ] "For clubs" cards show "passport complete %" instead of "AI potential", and "Video" / "With video" instead of "AI-analysed video". Return when: the AI decision (Q15 / `requirements.md` section 6).
- [ ] "For clubs" page note and invite popup say minors are contacted "via their guardian" only (prototype: "guardian and authorised agent"). Return when: agents can be marked as authorised for minors.
- [ ] Russian/Arabic counts still in one word form outside "For clubs" (B74 follow-up): `virtual_trials.club.age`, `opportunities.count`, `home.steps.training`, `virtual_trials.drills_done`, `virtual_trials.upload_all`, `passport.confirm_minor.text`. Return when: next i18n pass (plural mechanism exists now).
- [ ] "Photographers": badge "Profile declared, not checked" and note "Contactfoot has not checked them and takes no payment". Return when: the Administration page can check photographers.
- [ ] "No payment for now" texts on "Photographers" (banner, Photographer Pro popup intro + checkbox, own-profile "requested on {date}", Book popup). Return when: "Plans" and payments exist.
- [ ] Six demo photo studios on "Photographers". Return when: before launch (remove demo data).
- [ ] Four demo posts (and their likes) on "Community". Return when: before launch (remove demo data).
- [ ] "Sponsors": badge "Profile declared, not checked" and note "Sponsor profiles are declared by the sponsors and not checked by Contactfoot yet…". Return when: the Administration page can check sponsors.
- [ ] "Sponsors" pack prices ("from 500,000 F", "490,000 F a year", "on request") with "Indicative prices. No payment on Contactfoot for now…"; sponsor panel "Pack requested… (no payment for now)"; profile form "No payment for now…". Return when: "Plans"/payments exist and the client confirms the prices.
- [ ] Three demo sponsors and 2 demo applications on "Sponsors". Return when: before launch (remove demo data).
- [ ] Three example trial days (tagged "Example", with the note "Trial days tagged 'Example' are demo examples") and their 3 registrations on "Trial days". Return when: before launch (remove demo data).
- [ ] Sponsor profiles: new or changed profile texts held for review by a Contactfoot admin before they are public (B84: a word list never catches everything). Build with the Administration page; demo sponsors pre-approved.
- [ ] Guardian link: consent text "I am the parent or legal guardian of {name} and I am 18 or over. I consent to {name} using Contactfoot…" with the note "Temporary consent text: the final wording will be checked by a lawyer" (My passport › "Parent or guardian"). Return when: the lawyer's wording per country arrives (`requirements.md`).
- [ ] Guardian link: "No email is sent yet: tell your parent or guardian to sign in (or create an account with this email address) and open 'My passport'" (child's request form). Return when: email sending exists.
- [ ] Guardian link: "On hold: Contactfoot is checking this link" stays until an admin acts; nobody can release it yet. Return when: the Administration page exists.
- [ ] "News and scores": six example articles and four example matches tagged "Example", with the note "Articles and scores marked "Example" are there to show the page: they are not real news or real results." and "Example article to show the page: this is not real news." on the article page. Return when: before launch (remove demo data) or when the team publishes real articles.
- [ ] "News and scores" Scores note "Scores entered by the Contactfoot team. Live scores from a data provider will come later." Return when: the client chooses a scores data provider (`requirements.md` section 7).
- [ ] "News and scores" hero subtitle and note say articles are written by the Contactfoot team (the design says "AI-written summaries"). Return when: the AI decision (Q15 / `requirements.md` section 6).
- [x] Scam-word checks only read French and English (offers, Messages and "Community"). Done 2026-12-18 (B81): the shared checker reads all 8 languages, other digit styles, spaced/misspelt/look-alike contact words, bare domains, wa.me/t.me, social handles and money amounts.

## 0. Setup
- [x] Tools on E: — XAMPP PHP 8.4, Node 24, Composer (2026-12-11)
- [x] Laravel 12 + Inertia + React + TS starter kit in `backend/` (2026-12-11)
- [x] Expo SDK 58 app in `mobile/` (2026-12-11)
- [x] `packages/shared` folder with first code lists (2026-12-11)
- [x] SQLite database with WAL mode (2026-12-11)
- [x] Release tar script `deploy/make-release.ps1` (2026-12-11)
- [x] Git repo, pushed to GitHub (2026-12-11)
- [x] Notes files: questions, resume notes, work done, test log (2026-12-11)
- [x] Wire `packages/shared` into the web app (`@shared` alias) (2026-12-14)
- [ ] Wire `packages/shared` into the phone app
- [ ] Sanctum API tokens for the app
- [x] Translation system, all 8 languages (fr, en, es, pt, de, ru, zh, ar + right-to-left) for the web; extraction script reusable for each new page (2026-12-14)
- [ ] Translate Laravel's server messages (validation, login errors) into the 7 non-English languages
- [ ] Native-speaker review of the ~30 texts written by Claude (marked "manual" in scripts/i18n/specs)
- [x] Brand on the web: colours (incl. dark mode), fonts, logo, hero image from the prototype (2026-12-14)
- [ ] Restyle and translate the starter-kit pages (/login, /register, password reset, /settings)
- [ ] Favicon from the prototype

## Web: site frame and pages from the prototype (owner: build every page; screenshots in `page screenshots/`)
- [x] Header: logo, full menu with dropdowns, hamburger on small screens, language picker, notification bell (real data), sign-in/account button (2026-12-14)
- [x] Footer and floating "AI assistant" button (placeholder until Phase 4) (2026-12-14)
- [x] "Coming soon" page for every menu link whose page isn't built yet (2026-12-14)
- [x] Home page layout: hero + stats, greeting card, counters, recommended offers, next steps, all services grid (2026-12-14)
- [x] Home page: real numbers and recommended offers; translated position/country on the greeting card (2026-12-15)
- [x] Home for each account type: clubs/academies (own open offers + applications), admins (clubs to verify, open reports), agents/scouts/photographers/sponsors (latest offers, board numbers); recommended skips applied offers (B25, B28) (2026-12-15)
- [x] Offer links `opportunities?offer=<id>` from Home, My applications and the bell; closed/hidden offers read-only for applicants (B27) (2026-12-15)
- [x] Opportunities: translated Apply title (French space before colon), continents Africa first (B26) (2026-12-15)
- [x] Subfolder install: no "/public/" redirect for folder addresses without slash; successful `_deploy` runs logged on the test server (B19, B20) (2026-12-15)
- [x] Opportunities page (`opportunities.png`, Apply popup `apply_popup.png`): offers list, filters, match score, save, apply, report, My applications, player card side panel; board-activity panel (real recent offers) and rule-based offer checker (`packages/shared/src/offerChecker.ts`) instead of fake AI (2026-12-15)
- [x] Offer checker: warning-sign words for all 8 languages, one normalisation step (NFKC, digits of every script, look-alike letters, spaced letters, "(at)"/"[dot]") in `offerChecker.ts` and `ScamSignals.php`, same fixtures (B81); the checker's example is shown in the reader's language (2026-12-18)
- [x] Sign-in / create-account popup (email, role) and account popup (copy my data, erase my data, sign out) (2026-12-14)
- [x] Account types like the demo: Academy, Agent, Scout, Photographer, Sponsor — data, rules, test logins (2026-12-14)
- [x] Sign-up dialog: offer all 8 account types with translated labels (2026-12-14)
- [x] Hide a club's offers automatically when it loses verification (2026-12-14)
- [ ] Sign-in by phone SMS code (after email; needs SMS provider + countries)
- [x] My space › My passport (`myspace_mypassport.png`, Edit popup `editmypassport_popup1.png` + `popup2`; use date of birth, not age) — /passport (2026-12-15)
- [x] Passport: change visibility and delete media (2026-12-15)
- [ ] Passport: share link / public player card, data saver (shown as "coming soon" on /passport)
- [x] My space › My career (`myspace_mycareer.png`) — /career: players add/edit/delete own entries (year, optional end year, type incl. new `academy` code, stats, details), request a check; coaches/other roles get a message (2026-12-15)
- [ ] Career: review of check requests and setting "trial day" / "club confirmed" by clubs or admin (only the player's request is stored now; shown as "coming soon"); career entries for coaches
- [x] My space › Video studio (`myspace_visualstudio.png`) — /video-studio: upload, watch, rename, visibility, delete; tagging/clips/AI edit "coming soon" (2026-12-15)
- [x] My space › Virtual trials (`myspace_virtualtrials.png`) — /virtual-trials: verified clubs/academies post free trials (2–6 drills from `drills.json`), close them and review sent trials (watch, seen/shortlisted/declined, bell to player + guardians); players answer drills with Video studio videos or a new upload and send (application rules: date of birth, guardian for under-18s); Home counter + "first trial" step; migration `2026_12_16_100001` (2026-12-16)
- [x] Age range on offers and virtual trials (Q16): players outside the range still see them, but Apply / Send / attaching drill videos are refused with "This offer/trial is for players aged 18–23" (`User::ageRangeBlockReason`, in `applyBlockReason` and `trialBlockReason`); coach offers only when they set a range; Home "Recommended" leaves out offers outside the user's age; texts in 8 languages (2026-12-16)
- [ ] Virtual trials: AI scoring of drill videos (shown as "coming soon"); admin moderation/report of a trial; guardians seeing their ward's trials on the page
- [x] My space › Training (`myspace_training.png`) — /training: six lessons with a quiz each, progress stored per user (new table `training_lesson_completions`), Contactfoot Ready badge on My passport, Home step; B45 Home "Recommended" empty text (2026-12-16)
- [x] My space › Scholarships (`myspace_scholarship.png`) — /scholarships: five steps, open scholarships (three demo universities of the prototype, marked as demo; club-posted ones only while the club is verified), private tracker "My applications" (track a listed scholarship or add one by hand, set the status, remove) with the applying rules (players, date of birth, guardian for under-18s, age range, deadline); public page; texts in 8 languages; migration `2026_12_16_300001_create_scholarships_tables`, demo rows via `db:seed`; B46 quiz answers out of the JS (2026-12-16)
- [ ] Scholarships: clubs/academies (and admin) posting scholarships; deadline reminders; real university listings from the client
- [x] My space › Messages (`myspace_messages.png`, `coaches_message.png`) — /messages: protected inbox (tables `conversations`, `conversation_participants`, `messages`, migration `2026_12_16_400001_create_messages_tables`); conversations person ↔ club (all club staff, the person sees the club) or person ↔ person, opened from an application ("Message the club" in My applications), a sent virtual trial (player and club review) or `POST messages/contact/{user}` for the Coaches page's Contact button; safety (`Conversation`): only verified clubs/academies write first to under-18s or players without a date of birth, and only when a consented guardian exists; minors write first only with a guardian; guardians get a read-only copy; block/unblock, report (Report on the conversation, admin queue); rule-based warning under suspicious messages (offer checker + contact details/links), nothing hidden; unread conversations on Home (counter + step), shared props and the bell (new-message notification for the first unread message only), polled every 30 s and on tab focus; named limiters `messages` and `messages-poll`; export includes conversations; erased accounts show as "Deleted user"; texts in 8 languages (spec `46-messages.json`); demo conversations via `db:seed` (2026-12-16)
- [ ] Messages: admin view of reported conversations (Administration page); guardians replying (read-only for now); Contact buttons on the directories (Agents, Coaches and Photographers' Book done 2026-12-17); club applicant list page with "Message" (the endpoint exists); attachments
- [x] My space › Contactfoot Protect (`myspace_contactfootproject.png`) — /protect (`ProtectController`, public page): four safety rules; "Report a problem" (type, person/club/offer in free text, what happened, stay anonymous; sign-in to send, a guest's draft survives signing in) stored as a `Report` with `subject` and no target (migration `2026_12_17_200001_add_subject_to_reports_table`: `reports.subject`, `reportable_*` nullable), same open report not stored twice, counted in the admin Home; "Check an agent's licence": agent accounts on Contactfoot by name (never "verified": licences are not checked yet) + FIFA directory link + "Report this agent"; "My reports" (own reports incl. offer and conversation reports, Received / In progress / Closed); rule-based message/offer checker (offer checker + contact details/links, now shared in `packages/shared/src/offerChecker.ts` `checkMessage`/`hasOutsideContact`, also used by Messages), labelled "not AI"; help panel (minors rule, team contact = demo details marked as such via `CONTACT_IS_DEMO`, link to the Training scam lesson); limiters `protect-report`, `protect-lookup`; reports in "copy my data"; texts in 8 languages (spec `48-protect.json`) (2026-12-17)
- [x] Home club box: "You have no open offers on the board." without "yet" once the club has published before (`clubHasPosted`, 8 languages) (2026-12-17)
- [ ] Protect: admin queue must show free-text reports (`subject`, no target) on the Administration page; agent licence check by admins (then the agent check can say "licence checked"); offer checker words for es, pt, de, ru, zh, ar
- [x] Network › Licensed agents (`network_licensedagent.png`, Contact popup `agents_contact.png`) — /agents (`AgentsController`, public page): directory of agent accounts with a listed profile (table `agent_profiles`, migration `2026_12_17_300001_create_agent_profiles_table`: base country, up to 3 other countries, languages codes + other languages text, licence number/issuer, specialities, "may represent minors", listed, admin-only `licence_checked_at`/`licence_checked_by` via `AgentProfile::markLicenceChecked` + audit row, cleared when the licence changes); cards say "Licence declared, not checked" (never "verified"; "checked by Contactfoot" only after an admin check) + FIFA directory note; filters search / country / language / minors with real counts; "Unsure about an agent?" (FIFA directory, Check a licence → /protect); Contact popup (subject + message, sent as the first message through `messages.contact`; guests sign in, under-18s and players without a date of birth see the `clubs_only` reason, suspended accounts `suspended`); Report → `/protect?report=<name>` prefills Protect's report form (fake agent); agents edit their own profile on the page (`PUT agents/profile`, limiter `agents`; My passport links agents there); profile in "copy my data"; demo profile for agent@example.com (Karim Benali, licence `DEMO-0001`) via `db:seed`, created once; Home "All services" agents subtitle no longer says "FIFA-checked"; texts in 8 languages (spec `49-agents.json`). Players represented: not shown (no real data yet) (2026-12-17)
- [ ] Licensed agents: admin licence check UI on the Administration page (model method exists); "players represented" once agents can link players; server-side paging/filters when the directory grows past 300 profiles
- [x] Network › Coaches (`network_coaches.png`, Message → Messages `coaches_message.png`) — /coaches (`CoachesController`, public page): directory of coach passports the coach chose to show (migration `2026_12_17_400001_add_directory_fields_to_coach_profiles_table`: `coach_profiles.listed` default off, `availability_status` from new code list `coach_availability` = available / employed; `CoachProfile::inDirectory`: listed, coach account not suspended, never under 18 — the model also unlists minors); cards: initials, country, declared licence with "Licence declared, not checked" ("checked by Contactfoot" only after `markLicenceChecked`), speciality, languages, Available / Currently employed, availability text, current club; filters search / country / speciality / licence level / availability / language with real counts; "Are you a coach?" (coaching offers → Opportunities role=coach, guests create an account); Message popup → `messages.contact` (Messages safety: under-18s and players without a date of birth `clubs_only`, guests sign in, clubs write as the club) then opens the conversation; Report → `/protect?report=<name>&type=fake_profile` (Protect's form now offers "Fake profile"); coaches show/hide themselves on the page (`PUT coaches/listing`, limiter `coaches`) or in My passport (new "Status" and "Show my profile in Network › Coaches"; passport tag links to /coaches); demo: coach@example.com listed and available via `db:seed` (once, his later choices kept); texts in 8 languages (spec `50-coaches.json`); shared `components/network/directory.tsx` (badge, popup) also used by /agents; B65 wording fixed (2026-12-17)
- [ ] Coaches: admin licence check UI on the Administration page (model method exists); server-side paging/filters past 300 profiles; coach career entries
- [x] Network › For clubs (`network_forclubs.png`, Invite popup `forclubsinvite_popup.png`) — /clubs (`ClubsController`, public page): talent search for members of a verified club/academy only (`Club::recruitingFor`; guests get sign-in, players their own setting, unverified clubs and other roles an explanation; every action 403 for them); players listed only when they chose it (`player_profiles.in_talent_search`, default on, switch on the page or in My passport), have a date of birth and an active player account (`PlayerProfile::inTalentSearch`); cards: initials, position, age (from date of birth; never email/phone/date of birth), country of origin, Video / foot / height / dual nationality / women's football / "Minor: via guardian" tags, passport completeness instead of the prototype's "AI potential" (Q15), Watch the video (MediaPolicy, short-lived link), star = club shortlist; filters position / region of Africa (new code list `african_regions`) / country of origin with real counts / All-Men-Women (new `player_sexes`, "Men's or women's football" in My passport) / with video / dual nationality / my shortlist only / max age (14–30+), server-side, first 60 shown; "Invite to trial" popup (date, message) → `TrialInvitation::send`: first message of a conversation in Messages (context "Trial invitation: date"), Messages safety rules (under-18s only with a consented guardian, who gets a copy and the bell; no date of birth → refused), same date twice refused; Recruiter tools: My posted offers (open offers, links to /my-offers), Scouting notes (1–5 stars + observation, delete), My academy (name, U13–U21, goal, progress slider, remove) — shortlist, notes and academy private to the club's staff; limiters `talent`, `talent-invites` (player switch: `passport`); migration `2026_12_17_500001_create_club_recruiting_tables` (`player_profiles.sex`, `in_talent_search`; tables `club_shortlists`, `scouting_notes`, `trial_invitations`, `academy_players`); demo via `db:seed` once (marker `demo.talent_search` in audit_log): 7 prototype players, club@'s shortlist (2), 2 notes, 3 academy players, 1 invitation to Youssef El Idrissi; texts in 8 languages (spec `51-clubs.json`) (2026-12-17). Then (2026-12-17): Q18 — under-18s listed only with a consented guardian (`PlayerProfile::inTalentSearch`, also counts/shortlist/notes/invite; notes about players no longer listed kept, shown as "no longer in the talent search"; player told why in /clubs and My passport); invitations to the same player reuse one club–player conversation (new message with its date; migration `2026_12_17_600001` `trial_invitations.message_id`; blocked → refused); plural texts (`Intl.PluralRules` in shared `translate()`, B74)
- [x] Network › Photographers (`network_photographers.png`, Book popup `photographer_popup1/2.png`, Become Photographer Pro `becomeaphotographerpro_popup1/2.png`) — /photographers (`PhotographersController`, public page): directory of photographer accounts with a listed profile (migration `2026_12_17_700001_create_photographer_tables`: table `photographer_profiles` — name or studio, city, country, services from new code list `photo_services`, declared starting rate per match + currency from new code list `currencies` (shown with the reader's number/currency format), delivery time 24–120 h, listed, `pro_requested_at`, admin-only `checked_at`/`checked_by` via `PhotographerProfile::markChecked` + audit row, cleared when the name changes; table `photo_bookings`); cards: initials, city · country, "Profile declared, not checked" (never "verified"), services, delivery, "from … per match" or "Rate on request", no email/phone; filters country / service with real counts, "N photographers" (plural); "Book" popup (service, match date tomorrow–1 year, venue, message) → `PhotoBooking::send`: first message of the booker's conversation with the photographer in Messages (clubs book for the club, like `messages.contact`; Messages safety rules: under-18s are told to ask a parent/guardian, who books from their own account; players without a date of birth `clubs_only`; blocked refused; same service + date twice refused), Messages shows "Booking request: service · date" in the header and on the message (+ venue); Report → `/protect?report=<name>&type=fake_profile`; "Sign up as a photographer" opens Create my account with Photographer preselected; photographers fill in their profile on the page ("Photographer Pro" popup without payment: Step 1 profile + "interested in Photographer Pro" request, `PUT photographers/profile`); limiters `photographers`, `photographer-bookings`; profile and bookings in "copy my data", removed with the account; demo: the prototype's 6 studios (photographer@ = Studio Lagune Sport; Yaya's demo conversation is a booking request) via `db:seed` once (marker `demo.photographers` in audit_log); texts in 8 languages (spec `52-photographers.json`). No portfolio photos yet (2026-12-17)
- [ ] Photographers: portfolio (photographer's own photos/videos, never minors, through Media visibility rules); admin profile check and list of Photographer Pro requests on the Administration page (model method exists); Photographer Pro plan and payments (Plans page); booking status/quotes beyond Messages
- [x] Network › Community (`network_community.png`) — /community (`CommunityController`, public page): feed of posts, newest first, tabs All / Question / Tip / Result / Announcement (new code lists `community_categories`, `community_post_statuses`); guests read (as in the design), signed-in adults post (category + plain text up to 1,000 characters, shown as text), like (one per member and post, unlike) and report; club/academy staff post as their **verified** club (unverified clubs can't post); under-18s and players without a date of birth (B50, also guardian accounts) read, like and report but don't post (`CommunityPost::postBlockReason`); no contact button, so no conversation ever starts from a post; posts by authors now under 18 / suspended and club posts of clubs that lost verification are left out at read time (`CommunityPost::visible`); rule-based warning signs (same rules as Messages, server copy `App\Services\ScamSignals` checked against the shared `offerChecker.fixtures.json`; not AI): medium/high risk or contact details set `flagged_at` + audit row `community_post.flagged` and readers see the Messages-style warning (the poster sees it while typing); Report popup (reason, details, anonymous) stores a `Report` on the post: money or minor at risk → hidden pending review at once, any reason from 3 different people → hidden; the author still sees it, marked hidden, and gets a bell notification; author can delete (status `deleted`, kept for moderators); moderation model methods `hide` / `approve` / `remove` (admin only, audit_log); Protect "My reports" lists post reports; limiters `community-posts`, `community-likes`, `community-reports`; posts and likes in "copy my data", erased with the account; migration `2026_12_18_100001_create_community_tables` (`community_posts`, `community_post_likes`); demo: the prototype's 4 posts (coach@, Académie Horizon via academy@, Awa Diallo, Samuel Owusu) with 22 real likes via `db:seed` once (marker `demo.community` in audit_log); texts in 8 languages (spec `53-community.json`). No comments and no images (not in the design) (2026-12-18)
- [ ] Community: moderation queue on the Administration page (flagged / hidden posts, model methods exist); paging past 100 posts (scam-word lists for all 8 languages done 2026-12-18, B81)
- [x] Network › Sponsors (`network_sponsors.png`) — /sponsors (`SponsorsController`, public page): "For players" lists listed sponsor programmes (brand, type from new code list `sponsor_kinds`, country, what players get; badge "Profile declared, not checked", never "verified"; no email/phone; Report → Protect fake profile); Apply stores an application only (no message, no money) and rings the sponsor's bell (links to /sponsors); withdraw possible; only adult players with a date of birth apply for themselves; under-18s never apply: a consented parent/guardian applies for the child from their own account and the sponsor sees and writes to the parent only (never the child's name); child applications disappear for the sponsor when consent is withdrawn (`SponsorApplication`); sponsor accounts fill in their programme (show/hide; texts asking for/offering money or giving phone/email/link/WhatsApp refused, `ScamSignals`), see "Applications received" (name, position, country; parent: name only) with Message (messages.contact, B50 rules); "For brands and the diaspora": the design's 3 packs (`sponsor_packs`) with indicative prices, "Become a sponsor" = guests create a Sponsor account, sponsors ask for the pack in their profile (request only, no payment), others are told packs need a Sponsor account; admin `markChecked` (audit_log, new name clears it); limiters `sponsors`, `sponsor-applications`; export (`sponsorProfile`, `sponsorApplicationsMade/Received`) and erase (cascade); migration `2026_12_18_300001_create_sponsor_tables` (`sponsor_profiles`, `sponsor_applications`); demo: Sahel Telecom (sponsor@), Atlas Sportswear, Club des 100 Diaspora + 2 applications via `db:seed` once (marker `demo.sponsors`); texts in 8 languages (spec `54-sponsors.json`) (2026-12-18). B83 (2026-12-18): a parent who is also an adult player applies for themselves and for each consented child, one application per person applied for (`sponsor_applications.for_user_id`, migration `2026_12_18_400001_add_for_user_id_to_sponsor_applications_table`); cards say "for yourself" / "for your child"; the sponsor never sees the child
- [ ] Sponsors: check sponsor profiles and see pack requests on the Administration page (model method exists); real packs/prices and payment when Plans exist
- [x] Football › News and scores (`football_newsandscores.png`) — /news (`NewsController`, public, read only): articles written by Contactfoot admins only (no user or club posts; clubs announce in Community), plain text, no images, optional source name + http(s) link, versions in other site languages written by the team (`translations`, otherwise the original is shown with "Article in English"; no AI); tabs All / Africa / Transfers / Europe / Development (new code lists `news_categories`, `news_article_statuses`), lead article + list + "More news", article page /news/{id} (summary, body, source link, "More news"; drafts/hidden 404, admins preview); Scores panel (live first with minute, recent results, upcoming kick-off times; new code list `match_statuses`) from `App\Services\Scores` — provider `database` = scores entered by admins (`FootballMatch`), `api` placeholder for a licensed live-scores feed (config/scores.php, `SCORES_PROVIDER`, falls back to the admins' scores while unavailable, outside answers cached); Official sources (FIFA, CAF, UEFA); model methods with audit_log: `NewsArticle::write/edit/publish/hide`, `FootballMatch::enter/edit/remove`; migration `2026_12_21_100001_create_news_and_scores_tables` (`news_articles`, `football_matches`); demo: the prototype's 6 headlines (8 languages) and 4 matches, tagged "Example", via `db:seed` once (marker `demo.news_scores`), kept recent by `demo:refresh-dates` unless an admin changed them; texts in 8 languages (spec `57-news.json`) (2026-12-21)
- [ ] News and scores: admin screen on the Administration page to write/edit/publish/hide articles and enter/update/remove matches (model methods exist); live scores from a data provider once the client chooses one (`requirements.md` section 7; `ApiScoresProvider` to fill in); paging past 60 articles
- [x] Football › Trial days (`football_trialdays.png`) — /trial-days (`TrialDaysController`, public page): list of open in-person trial days of verified clubs/academies (date block, city · title, country, organiser, "Free", "Verified organiser", places left, age range, position, programme), soonest first (`TrialDay::publiclyVisible`); clubs post (`TrialDay::post`: verified club, free-trial declaration, date within a year, 1–500 places; title/venue/programme checked by `ScamSignals`: money, "guaranteed" contract/visa or outside contact refused) and cancel (bell to registered players and their guardians), see registrations (name, age, position, country) only while verified, "Message" through Messages (`messages.trial_day`); players register/withdraw (`TrialDayRegistration::register`: date of birth, age range Q16, counting guardian for under-18s who gets a bell, one per event, capacity counted in a transaction), "My registrations" keeps cancelled/hidden ones ("Registration blocked"); anyone signed in reports, "asks for money" hides it pending review (audit_log); new tables `trial_days`, `trial_day_registrations` (migration `2026_12_21_200001_create_trial_days_tables`, checked on MariaDB), code lists `trial_day_statuses`, `trial_day_registration_statuses`; limiters `trial-days`, `trial-day-registrations`; export covers registrations, erase removes them and the guardians' bells naming the child; 3 example events (db:seed once, marker `demo.trial_days`, kept ahead by `demo:refresh-dates`); 8 languages (58-trial-days.json) (2026-12-21)
- [ ] Trial days: moderation on the Administration page (hidden/reported events; `hide`/`remove` model methods exist, no "restore" yet); clubs editing an event (cancel + post again for now); reminder bell before the event; parents seeing their child's registrations on the page (bell only now); attendance at the event → career "checked at a trial day" (see the Career review task)
- [ ] Football › Women's football (`football_womansfootball.png`) — /womens-football
- [ ] Data › My estimated value (`data_myestimatedvalue.png`) — /value
- [ ] Data › Compare players (`data_compareplayers.png`) — /compare-players
- [ ] Data › Free agents (`data_freeagents.png`, Contact popup `freeagents_contact.png`) — /free-agents
- [ ] Data › Compare offers (`data_compareoffers.png`) — /compare-offers
- [ ] Data › FIFA training rewards (`data_fifatrainingrewards.png`) — /training-rewards
- [ ] Plans (`plans.png`, Gift Player Pro popup `giftplayerproplans_popup.png`) — /plans (display only; payments are a later task)
- [ ] Administration (admin only; no screenshot yet) — /admin — incl. mail settings entered by an admin (Q21): SMTP form, test email; then guardian invitations by email + email confirmation before accepting (closes B99); list of on-hold guardian links with their reports + "Release" / "End link" buttons (model methods exist, B102)

## Test server (our own server, to show the client the work done)
Target: https://testcaresortwork.co.in/ContactFoot/ (LiteSpeed shared hosting, subfolder). Not the client's final domain.
- [x] Subfolder support (2026-12-14): every link, asset and redirect works under `/ContactFoot/` (base-aware `pagePath()`, Ziggy, Vite build with `ASSET_URL=/ContactFoot`, root `.htaccess` sending requests to `public/` and blocking `.env`, storage, database); test locally under XAMPP Apache at http://localhost/ContactFoot/
- [x] Release tars for the test server: `make-release.ps1` makes update tars (only changed files + list of files to delete) by default, `-Full` for the whole site; base = `releases/last-release.json` (2026-12-15)
- [x] First-deploy kit for the test server: `deploy/env.testserver.example`, `deploy/make-first-deploy-db.ps1`, protected `/_deploy` page (migrations without SSH), steps in README (2026-12-14)
- [x] First full tar for the test server built and tested under Apache at /ContactFoot/ (2026-12-14)
- [x] Upload the first tar to the test server and check it there (2026-12-14)
- [x] Opportunities: switch the temporary "Coming soon" route in `routes/web.php` back to `OpportunitiesController` (2026-12-15)
- [ ] Access to our test server (FTP or cPanel; SSH if available) — from the owner
- [ ] First upload, create database file, run migrations, smoke test on the test URL

## Final launch on the client's domain (later)
- [ ] Domain, hosting and accounts from the client (`notes/requirements.md`)
- [ ] Release for the client's domain (root or subfolder, as their hosting needs)

## Phone app (Expo)
- [ ] App frame: navigation matching the web menu, language picker (8 languages, RTL), notification bell, sign-in
- [ ] Theme: colours, fonts, logo
- [ ] Home screen
- [ ] Opportunities screen
- [ ] Every other page as on the web
- [ ] Automated checks before each push (PHP tests, web build, app type-check)
- [ ] Error tracking (choose service)

## Phase 1 — Core marketplace (version 1, launch gate)

### Weeks 1–2: design and data model
- [ ] Screen designs for web and mobile from the prototype
- [x] Migrations + models for all spec tables (+ club_members, application_status_history), MySQL-compatible (2026-12-14)
- [x] Code lists as shared JSON (196 countries, positions, offer types, statuses…) used by PHP and TypeScript (2026-12-14)
- [x] Access policies per role + safety rules (publish, apply, minors, reports, audit log) and rule-based match score in PHP and TS (2026-12-14)
- [x] Demo seed data (13 offers, clubs, players, test account per role) (2026-12-14)

### Weeks 3–6: accounts, passport, career, media
- [ ] Sign-up / sign-in (method per Q2) on web and app; role choice
- [x] Guardian link for under-18s (age from date of birth, never an editable age) — My passport › "Parent or guardian" (Q20): the child (player or coach under 18 by date of birth) names a parent or guardian by email (same answer whether or not an account has it; waits for a sign-up with that email; bell at send, sign-up and sign-in, Home step); the account with that email (player/coach, not under 18) accepts by ticking "I am the parent or legal guardian and 18 or over" or declines; either side ends the link; the child reports it (link on hold until an admin checks; any report about the guardian's account too). The link counts only while the child is under 18 and both accounts are active (`Guardian::scopeCounting`, used by applications, Messages copy, talent search, Q19 rights, Sponsors, policies); ending it removes the guardian's copy of the child's conversations. Table `guardian_invitations` + `guardians.on_hold_at` (migration `2026_12_18_500001_create_guardian_invitations_table`); limiter `guardian-invites`; export and erase include links; demo: minor@ → parent@ waiting (2026-12-18)
- [ ] Guardian link: admin check of links on hold (`Guardian::releaseHold` / `end`, audit log) and a report-a-guardian entry on "Contactfoot Protect". Build with the Administration page
- [ ] Guardian link: email the invitation (and check the email address belongs to the person) once mail sending is set up; until then anyone who signs up with that email can accept
- [x] Player passport: identity, position, foot, height, origin, second nationality, residence, bio (+ video link) (2026-12-15)
- [x] Coach passport: licence (admin-checked; changing it clears the check), speciality, languages, availability (2026-12-15)
- [x] Completeness score that updates live (players and coaches; same numbers on Home, Opportunities card, My passport) (2026-12-15)
- [x] Career entries with verification level (declared / trial day / club confirmed): player declares only; editing a checked entry makes it declared again (2026-12-15)
- [x] Video storage interface (`config/video.php`, `App\Services\Video`): "local" driver = private server disk, short-lived watch links checked against the media rules, upload progress, size limit (100 MB, shows PHP's lower limit), real file type check (2026-12-15)
- [ ] Video upload to Cloudflare Stream: "cloudflare" driver (stub in `CloudflareVideoDriver`) — direct upload from the phone, MP4/MOV up to 500 MB, resumable, signed playback; needs the client's account
- [ ] Move videos from the server disk to Cloudflare Stream once the account exists (or keep old ones local: rows keep their driver)
- [ ] Photo upload to private storage with short-lived links
- [x] Media visibility: public / verified clubs only; minors' and no-date-of-birth media never public (choice in Video studio and My passport) (2026-12-15)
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
    - [x] Bell notification to the club's staff when a player applies (B24) (2026-12-15)
- [ ] Offline cache: offers list, saved offers, own passport; queued uploads/applications

### Weeks 11–12: clubs, admin, reporting
- [ ] Club sign-up with federation proof documents
- [ ] "Pending verification" state until approved
- [x] Club dashboard: My space › My posted offers (/my-offers, `ClubOffersController`, menu for club/academy accounts only): post an offer (player/coach, type, position, country/city, level/league, ages, requirement, description, deadline, women's, free-offer declaration), save drafts (unverified clubs too, with the reason they can't publish), publish/close/reopen/delete draft only through `Offer::publishByClub`/`closeByClub`/`deleteDraftByClub` (audit rows `offer.published|closed|reopened`), new offer status `closed`; offers hidden by a lost verification can be reopened once verified again, moderated ones stay locked; rule-based offer checker on the texts before publishing; applicants per offer (match %, age, under-18 tag, message, video, status select via `Application::decideByClub` with history and one bell per decision to the player + guardians, "Message" via `messages.application`); Home club counters/offers link there, "Post your first offer" step; Opportunities cards show city and the club's description; limiters `club-offers`, `club-applications`; texts in 8 languages (spec `47-club-offers.json`); no migration (2026-12-17)
- [x] Demo data stays usable on the test site (B57): demo deadlines 6–12 months ahead (`App\Services\DemoDates`), `php artisan demo:refresh-dates` (test site only, demo rows only, idempotent, through the model; hidden/removed/reported offers untouched), run by `/_deploy` after `db:seed` when "Also add the demo data" is ticked; Home club step says "Post an offer" (not "first") once the club has published before (`home.steps.post_another_offer`, 8 languages); no migration (2026-12-17)
- [ ] Admin: external offers (client request 2026-12-17): admin pastes a job link (e.g. LinkedIn) → offer form pre-filled (AI fills it once the client's AI account exists; manual until then), marked "Found on the web, not verified", links to the original; apply on the original site
- [ ] AI scout: daily automatic collection from allowed football job sites (not LinkedIn: its terms forbid it), scam check, admin approval; on/off switch in Administration, off until the client shares the AI account
- [x] Applicant list: watch videos, change status; replies to minors go to guardian (in My posted offers) (2026-12-17)
- [ ] Report button on any offer/profile (2 taps, anonymous option, rate-limited)
- [ ] Admin console: club verification queue, report queue, remove offer, suspend account, enter curated offers
- [ ] Admin/support screen to correct a minor's date of birth (B33: users can't change it after saving an under-18 date)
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
- [x] Messages (protected inbox) (2026-12-16; see My space › Messages)
- [x] Licensed agents directory (2026-12-17; licences declared, the admin FIFA check is still to do on the Administration page)
- [x] Coaches directory (2026-12-17; licences declared, admin check on the Administration page still to do)
- [x] Club talent search, shortlists, trial invitations, scouting notes, academy tracker (Network › For clubs, 2026-12-17)
- [x] Trial days (verified events, paid "guaranteed" events blocked) (2026-12-21; see Football › Trial days)
- [ ] Free agents list
- [x] Protect: offer checker, agent licence lookup, "my reports" (2026-12-17; licence lookup = Contactfoot agent accounts until licences are checked)

## Phase 3 — Payments
- [ ] Subscription plans (Player Pro, Coach Pro, Club/Agent), monthly/yearly
- [ ] Mobile money (CinetPay + second provider for Ghana, Nigeria, Kenya, Morocco)
- [ ] Referral codes, gifted plans
- [x] Photographers directory and booking requests (2026-12-17; see Network › Photographers: requests go through Messages, no payments yet)
- [x] Sponsors (2026-12-18; see Network › Sponsors: programmes and applications, packs are requests only, no payments yet)

## Phase 4 — AI and video
- [ ] AI scouting agent (collects offers from the web)
- [ ] AI video analysis and player ratings (research task first): scoring of virtual-trial drill videos and match videos, passport AI ratings, Video studio AI edit — needs client decision on service and budget (Q15)
- [ ] Video studio (tagging, highlights)
- [ ] Virtual trials
- [ ] AI assistant
- [ ] Estimated value
- [ ] Compare players

## Phase 5 — Content and tools
- [x] Training lessons with quizzes and badge (2026-12-16)
- [x] Scholarships (US/Canada) with tracker (2026-12-16)
- [x] Community (posts, likes, moderation) — see Network › Community (2026-12-18; admin moderation UI with the Administration page)
- [ ] Women's football hub
- [x] News and scores (2026-12-21; see Football › News and scores: written by the team, scores entered by admins until a data provider is chosen; admin screen with the Administration page)
- [ ] Compare offers
- [ ] FIFA training rewards calculator
- [ ] Six more languages after native review (es, pt, de, ru, zh, ar + right-to-left)
