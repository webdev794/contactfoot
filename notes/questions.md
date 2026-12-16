# Questions and requirements for the project owner

Claude writes here whenever it needs a decision, an account, a file or information from you.
Answer under each question (or just tell Claude in chat); answered items move to **Answered** with the date.

Status: **open** = waiting for you · **blocking** = work on that part is stopped until answered

---

## Open

### Q14. Video upload size on the test server (open, not blocking) — 2026-12-15
Video studio keeps videos on the server (private folder) until the client's Cloudflare account exists. The site allows 100 MB per video, but PHP on a host often allows less (XAMPP here: 40 MB). On the test server, please set `upload_max_filesize` and `post_max_size` to at least `110M` (cPanel "MultiPHP INI Editor" or "Select PHP Version › Options"), or tell us the limit you want. The Video studio page shows the lower limit until then. Also: disk space on the host for videos (20 videos × 100 MB per player at most)?

### Q15. AI features: service and budget (open, not blocking; ask the client) — 2026-12-16
The demo shows AI in several places: scoring of virtual-trial and match videos, player ratings on My passport, the AI video edit in Video studio, the AI scouting agent and the AI assistant. None of these is built yet; the pages say "coming soon" and show no made-up scores. To build them the client must decide: (1) does he want them in the first version or later; (2) budget, since an AI service (e.g. Claude or another AI provider for text and assistant; a video-analysis service for scoring videos) is paid per use; (3) the account should be in the client's name, like the other services in `requirements.md`. Not yet asked to the client; add it to the next message to him.

---

## Answered (2026-12-14) — details

- **Q1 Launch countries:** as in the demo (full country list).
- **Q3 Who verifies clubs:** any Admin account; demo admin admin@example.com; documented in README "Defaults taken from the demo".
- **Q4 Version 1 scope:** build like the demo (all pages).
- **Q5 Prototype ownership:** confirmed (client sent it); make it exactly like the demo.
- **Q6 Domain and hosting:** waiting for client → `requirements.md`.
- **Q7 Service accounts:** waiting for client → `requirements.md`.
- **Q8 App identity:** everything from the prototype; package ID `com.contactfoot.app` (client to confirm in `requirements.md`).
- **Q9 Footer contact:** waiting for client → `requirements.md`.
- **Q10 Guardian role:** like the demo, which has no guardian account type (guardian account linked to the minor). Also from the demo: sign-up offers 8 account types (Player, Coach, Club, Academy, Agent, Scout, Photographer, Sponsor).
- **Q11 Club loses verification:** yes, hide its offers automatically.
- **Q12 UK nations:** like the demo, which uses "United Kingdom" as one country.
- **Q13 Pages needing sign-in:** default applied; client to confirm in `requirements.md`.

<!-- original questions kept below for reference -->

### Q1. Launch countries for version 1 — answered 2026-12-14
Which countries does version 1 launch in (e.g. Côte d'Ivoire, Senegal, Cameroon, Mali…)?
Needed for: country lists, phone number formats, currency display (CFA franc / euro), legal review.
Answer:Just add as per demo website shared. Dont it have these details? 

### Q3. Who verifies clubs and handles reports? — answered 2026-12-14
Name(s) of the Contactfoot staff who get admin accounts.
Answer: Just make as per demo website shared. Create a file readme.md in it mention these details added, if need changed, I will inform you. 

### Q4. Any phase 2 page needed in version 1? — answered 2026-12-14
Version 1 = Home, Opportunities, My passport, My career, Club posted offers, Report, Admin. Should anything else (e.g. Messages, Agents) move in?
Answer: Just as do like in demo first.

### Q5. Prototype ownership — answered 2026-12-14
The spec notes the prototype is hosted in an account outside this organisation. Please confirm you own the name "Contactfoot", the design and the texts.
Answer: Yes, client sent this url to me, so make it exactly like demo. 

### Q6. Domain and shared host details — answered 2026-12-14
- Domain name for the website (and for the API the app calls, e.g. `api.yourdomain.com` or same domain).
- Hosting provider, and whether it has SSH access (needed to run `php artisan migrate`; without SSH we add another way).
- PHP version available on the host (needs 8.3 or newer, 8.4 preferred).
Answer: we do not have logins of domain name yet, create a file named requirements.md and add in it. Will send client later. 

### Q7. Accounts to create — answered 2026-12-14
| Account | Needed for | When |
|---|---|---|
| Cloudflare (Stream) | Video upload and playback | Weeks 3–6 (video upload) |
| Expo (expo.dev) | Building Android/iPhone apps, push notifications | When first sharing the app |
| Firebase project | Android push notifications | Weeks 7–10 |
| Google Play Console ($25 once) | Publishing Android app | Before launch |
| Apple Developer ($99/year) | iPhone app, TestFlight | Before iPhone testing |
| Email sending service (e.g. Brevo, Mailgun, or host's SMTP) | Sign-up and status emails | Weeks 7–10 |
Answer (which exist already, who owns them): add in requirements.md new file, I will send client.

### Q8. App identity — answered 2026-12-14
- App name in the stores (e.g. "Contactfoot").
- Package ID, e.g. `com.contactfoot.app` (cannot be changed after the first store release).
- Logo / icon files, brand colours (or should we take them from the prototype?).
Answer: Take everything from prototype, if client asked to change, will inform later. 

### Q9. Footer contact details — answered 2026-12-14
The prototype's footer shows contact@contactfoot.app and +225 07 00 00 00 00 (placeholders). What are the real email and phone?
Answer: Add in requirements.md new file, will ask client. 

### Q10. Guardian role — answered 2026-12-14
Parents/guardians of under-18 players currently sign up as role "player" and are linked to the child. Should there be a separate "Guardian" account type (simpler screens, no player passport)?
Answer: Just make like demo and you got pdf mockup as well, I guess, check there. 

### Q11. Club loses verification — answered 2026-12-14
If an admin removes a club's verification, should its published offers be hidden automatically? (Recommended: yes.)
Answer: Yes.

### Q12. England, Scotland, Wales, Northern Ireland — answered 2026-12-14
The country list follows ISO (all four are "United Kingdom"). In football they are separate federations. Show them separately? (Recommended: yes, for clubs and offers.)
Answer: Yes, do like demo, if possible. 

### Q13. Which pages need sign-in? — answered 2026-12-14
Default unless you say otherwise: personal pages (My passport, My career, Messages, Video studio, Virtual trials, My estimated value, applications) need sign-in; public pages (Opportunities list, directories, news, trial days, plans, training, scholarships) are open to everyone, with sign-in asked only when acting (apply, contact, save).
Answer: Yes, if you want me to ask client, add in requirements.md new file. 

---

## Answered

| Date | Question | Answer |
|---|---|---|
| 2026-12-11 | Stack | Laravel + Inertia + React (web), Expo (Android/iPhone) |
| 2026-12-11 | Database | SQLite; deploy by uploading and extracting a tar on shared hosting |
| 2026-12-11 | Where tools live | Everything on E: drive |
| 2026-12-11 | Git | Push to github.com/webdev794/contactfoot at end of day |
| 2026-12-14 | Q2 Sign-in method | Email + password now; phone SMS code later |
| 2026-12-14 | Languages | All 8 now (fr, en, es, pt, de, ru, zh, ar with right-to-left), using the prototype's translations |
| 2026-12-14 | Scope | Build every page of the prototype (not only version 1); owner adds screenshots to `page screenshots/` |
