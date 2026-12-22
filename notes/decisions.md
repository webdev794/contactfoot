# Decisions (answered questions)

Answers from the owner, moved here from `questions.md`. Newest at the bottom of each list.


## Answered 2026-12-14 — summary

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
| 2026-12-16 | Q16 Age range on offers and trials | Owner approved the suggestion: players outside the age range still see the offer/trial, but Apply / Send is blocked with a clear message ("This offer is for players aged 18–23"). Not asked to the client. |
| 2026-12-16 | Q14 Video upload size on the test server | Already set: `upload_max_filesize` and `post_max_size` = 512M on the test server. The site limit (VIDEO_MAX_MB=100) applies. |
| 2026-12-17 | B50 Minors in Messages | Claude's safety default (told to the owner 2026-12-16, no objection): only verified clubs/academies (with a consented guardian, who gets a copy) ever write in a conversation with an under-18 or a player without a date of birth. No other adult (agent, scout, photographer, coach, sponsor, unverified club, adult player) writes there, even if the minor opened it; a minor can't open a direct conversation with them. Consent withdrawn or club unverified: writing stops, old messages stay readable. |
| 2026-12-17 | Q17 Coaches without a date of birth | From the spec PDF: under-18 rules are for players (date of birth is in `player_profiles` only; `coach_profiles` has none). So a coach without a date of birth stays listed and can be messaged; no change. A coach who enters an under-18 date keeps the minor protections already built. |
| 2026-12-17 | Q18 Players in the clubs' talent search ("For clubs") | Owner: "do as per your understanding, based on what the documents say". Spec: talent search is a core club feature; minors: guardian link, replies go to the guardian, media never public; prototype: "Under 18: limited visibility and guardian consent". So: adults shown by default (they can untick it); under-18s shown only when a guardian has given consent (and they did not untick it); no date of birth → never shown. |
| 2026-12-18 | Q19 Guardians without a date of birth (B76) | Owner approved Claude's suggestion: a guardian with a linked child whose consent is given counts as an adult for booking photographers, messaging and posting in "Community"; no date of birth needed. Not for the clubs' talent search (a guardian is not listed). Documents: guardian acts for the minor (club replies and trial offers go to the guardian); nothing about the guardian's own date of birth. |
| 2026-12-18 | B79 Erasing an account with reported Community posts | Claude's safety default (told to the owner 2026-12-18): posts that were reported or flagged as risky are kept for moderators with the author shown as "Deleted user" (no name, no link to the account); all other posts and likes are erased. Matches the spec ("keeps only anonymised audit rows") and Messages. |
| 2026-12-18 | Q20 How a guardian link is confirmed (B80) | Documents only say under-18s need a linked guardian account, the link stores a consent date, and consent wording needs a lawyer per country. Nothing on how it is confirmed, so owner said: do as suggested. Rule: the child names the guardian's email; the guardian accepts from their own account and ticks "I am the parent/legal guardian and over 18"; the link counts only while the child is under 18 and both accounts are active; any report about a guardian puts the link on hold for an admin check. No date of birth asked (keeps Q19). Consent text is a placeholder until the lawyer's wording. |
| 2026-12-18 | B84–B86 checker and sponsor rules | Claude's defaults (told to the owner 2026-12-18): the rule-based checker gets a 2nd round of common misses but will never be complete, so sponsor profile texts get an admin review step with the Administration page. Not flagged as money: "the club pays the trip", transfer news, a photographer's price. Sponsors may not ask for or offer money in their public profile ("we pay your fees" refused; they describe kit, data, plans). When a child turns 18, the parent's application for them ends and the player can apply himself. |
| 2026-12-18 | B96, B97, B99 guardian link safety | Claude's safety defaults (told to the owner 2026-12-18): a guardian request to an under-18 (by date of birth) creates no bell, Home step or panel entry for them; a report in Messages about a guardian puts the link on hold (Protect free-text reports can't, admin queue later); an account can't change its email to one with a waiting guardian request. Holding links accepted by new accounts was not chosen (no admin screen yet, it would block real parents); the real fix is email checking (Q21). |
| 2026-12-18 | Q21 Email for the guardian link | Owner: email is not mandatory now; the client's hosting may differ. Build email so an admin enters the mail settings (SMTP host, port, user, password, sender) on the Administration page; password stored encrypted, never shown again; a "Send test email" button. Until set: no emails, site works as now (B99 gap stays, shown in Administration as a warning). Once set: guardian invitations are emailed and a new account must confirm its email before it can accept a guardian request (and other email-based features can use it). |
| 2026-12-21 | B102 Reports that hold a guardian link | Claude's safety default: a Messages report holds a guardian's links only if the guardian wrote in that conversation before the report, the reason is a safety one (minor safety, harassment, asks for money, inappropriate content), and the reporter caused no other hold in the last 24 h. Other reports are saved for the admin queue. The child's own report always holds. Admin release/end via model methods; buttons on the Administration page. |
| 2026-12-21 | B105 Report reasons | Claude's default: report dialogs (Messages, Community, offers, My passport guardian link, Contactfoot Protect) preselect no reason; the person must choose one ("Choose a reason…", Send off until then; the server refuses none). Protect keeps the type filled in by "Report this agent / profile" from the directories. |
| 2026-12-21 | Trial days: data model and paid events | Claude's default: trial days get their own tables (`trial_days`, `trial_day_registrations`), not Offer/Application with a "trial day" type: an event has a date, time, venue, places and registrations that can be withdrawn, and offers would have leaked into every offers list, the match score and the apply flow. Same safety rules as offers (verified club, free-trial declaration, read-time scope, report for money → hidden). Every trial day is free for players: the prototype's paid example ("Pitch and filming costs only", 5,000 F) is not allowed, texts asking for money, promising a "guaranteed" contract/visa or giving an outside contact are refused (spec: "paid 'guaranteed' events blocked"). B113: a match still "live" 3 h after kick-off shows under results as "Score to be confirmed" (display only). |
| 2026-12-21 | B117: a club whose trial day (or offer) is hidden for "asks for money" can still message its registered players/applicants | Claude safety default: while hidden for that report, the club can't start or continue messages through that event/offer (refused with a short reason); registrations/applications stay. Admin review restores it later. |
| 2026-12-21 | B117 details (how it was built) | Claude's default: "held" = the offer / trial day is hidden **or removed** and has an "asks for money" report (`HeldForMoneyReport::isHeldForMoneyReport`). Only the club side is stopped, and only in conversations about that application / registration (`Conversation::contextHeldForMoney`, code `messages.errors.under_review`); the player (and the guardian's read-only copy) can still write and report, the club's direct conversations and its other offers' conversations go on. Hidden for another reason (e.g. an admin check) does not stop messages. Putting it back to published lifts it (no admin "restore" button yet). Virtual trials can't be reported, so they are not concerned. |
| 2026-12-21 | Football › Women's football: what the page shows | Claude's defaults (spec: "Offers, players and coaches for the women's game"; Q15, Q18, B50): only real data, no ratings, rankings or AI. Offers = `offers.is_womens` (publicly visible); players = women's football passports in the talent search (`sex = female`, Q18 rules); **everyone sees the number, only members of a verified club see the names** (name, position, age, country, as Network › For clubs; contact through the talent search / Messages, not from this page) — the design shows names to everyone, but players only agreed to be found by verified clubs. Coaches: new declared field "I coach in women's football" (`coach_profiles.womens_football`, My passport), listed coaches only. Trial days: new "Women's football trial day" box when a club posts (`trial_days.is_womens`). News: new category "Women's football" (`womens`) for the team's articles (new tab on /news). Sponsors and scholarships can't be marked yet: honest "will come later" text with links. Hero numbers = the site's usual ones (open offers, countries, new today). |
| 2026-12-22 | Data › My estimated value: formula and data | Claude's defaults (spec: "Value estimate with every factor shown", "credible only with real videos and verified career entries"; prototype `estValue`; Q15): rule-based, labelled "not AI", the prototype's factors and figures unchanged; real data only, a factor without data is neutral (×1) and says so. Age from the date of birth; goals + assists per match from the most recent season / academy year with matches in My career (call-ups and awards never; **not counted for goalkeepers**: neutral, a keeper isn't marked down for not scoring); virtual trial score always neutral (virtual trials are not scored, Q15). **Data reliability** = best check level of the career entries (declared ×0.85 / trial day ×1 / club confirmed ×1.1, range ±35/25/15 %, prototype); "nothing checked" (also no entries) counts as declared, not as missing data, else adding a declared entry would lower the value; passport completeness widens the range by 10 points while under 50 %. No league level = no figure (factors still shown). Months left on contract are counted down by one each month from the day the player saved them. Base euros per league level are placeholders in `config/estimated_value.php` (client question `requirements.md` section 8). CFA francs at the fixed parity 655.957, rounded to 1,000 F; euros rounded to 100. |
| 2026-12-22 | Data › My estimated value: who sees it, minors | Claude's safety defaults (spec: minors protected, guardian acts for them; Protect: "never pay"): the estimate is **private** to the player, plus a parent or guardian whose link counts (Guardian::scopeCounting) for an under-18 (read only, `/value?child=`); never shown to clubs, agents or other members, never in another page's data or public props (Compare players / Free agents will need their own decision). **Under-18s, and players without a date of birth, see no price in euros or CFA francs and no projection** (also in the guardian's view): only the factors and tips. Reason: a price for a child can be used to pressure a family or ask for money, FIFA restricts international transfers of minors, and the documents never ask for it. Every page shows "indicative, not an offer or a guaranteed price" and "Nobody may ask you to pay anything because of this figure… report it" (link to Contactfoot Protect). "Confirmed by the club" only from a real `club_confirmed` career entry. Settings (league level, playing time, months left) are the player's own, validated with the code list `value_league_levels` and limits; only the player changes them. |
| 2026-12-22 | B121 day-month dates | Claude's default: a date shows its year whenever it is not in the current year ("Closes 23 Oct 2027", "Closes 23 Oct" this year), through one shared helper (`shortDate` / `otherYear` in `packages/shared/src/i18n/dates.ts`); dates that always showed the year keep it. |
| 2026-12-22 | Data › Compare players: who uses it and who can be picked | Claude's defaults (spec: talent search is a core club feature; Q18; B50; the estimate is private): only staff of **verified clubs and academies** compare (`Club::recruitingFor`, as /clubs; unverified or suspended clubs, guests and other roles get the explanation and no player data). The players they can pick are **exactly their talent search** (`PlayerProfile::inTalentSearch`: own choice, date of birth, active account; under-18s only with a consented guardian), shortlist first; picks are passport ids checked against that set (never user ids). **Players never browse or compare other players** (that would open the talent search to everyone): a player sees only their own column, "What clubs see when they compare you". Nothing is stored (no saved comparison), so no export/erase change beyond the contract choice. |
| 2026-12-22 | Data › Compare players: rows and what is left out | Claude's defaults (Q15, estimate private, value settings private): real data only — position, age (never the date of birth), country of origin, height, strong foot, men's or women's football, latest season with matches in My career (matches, goals, assists, with that entry's check level), passport complete %, best check level of the career entries, has a video; highest number in green as in the design. **No estimated value** (private to the player, decisions 2026-12-22; a note says so). **No Pace / Shooting / Passing / Dribbling / Defending / Physical numbers and no radar**: in the prototype they are AI ratings from video (Q15); the page says "Player attributes from video will come later". Never email, phone, date of birth or user ids in the props. |
| 2026-12-22 | Data › Compare players: contract months left | Claude's safety default: value settings stay private, so the contract row shows the months left **only when the player ticks "Show the months left on my contract to verified clubs"** on My estimated value (new `value_settings.contract_visible_to_clubs`, **off by default**; only that number, never the league level, playing time or the estimate); otherwise "Not shared" (which never tells whether the player gave a number). **Never for under-18s or players without a date of birth**, even if the box was set before (read-time rule `ValueSetting::contractForClubs`; the server refuses the box for them). 0 months shows "Free agent". Declared by the player, not confirmed by the club (client question `requirements.md` section 9; Free agents will reuse it). |
| 2026-12-22 | Fewer client questions (owner) | Owner: "I do not want many client questions." Agents decide from the documents (spec PDF, prototype, client letter in requirements.md) and record the decision here; a client question only when the documents say nothing and no safe default exists (e.g. money figures, accounts, legal texts). The main session checks every proposed client question against the documents first. |
| 2026-12-22 | Compare players: estimated value and AI ratings | From existing decisions, no new client question: the estimate stays private (section 8 safety default) and the pace/shooting/... ratings wait for Q15 (section 6); the page says "Player attributes from video will come later". |
| 2026-12-22 | Contract status shown to other clubs (Compare players, Free agents) | From the prototype's "Free agents" page: "Contract status declared by players and confirmed by their club before publication. … minors are not shown here." So months left / free-agent status reach other clubs only after the player's current club has confirmed it, never for under-18s; the player's opt-in stays. Built with "Free agents" (stream A, next), which also switches Compare players' contract row to confirmed-only. |
| 2026-12-22 | Data › Compare players: fixes after testing (B124–B139) | Claude's defaults within the rows above, no client question: **latest season** = the latest season / academy entry with matches, also when goals and assists were left blank ("—", out of the green comparison); My estimated value keeps its own rule (skips such seasons for its goals + assists factor), so estimates don't move (B125). **Pickers keep their place** (`?players=8,,10`: an emptied picker 2 leaves Youssef in picker 3 with his colour, B128); when no valid player is left in the link, picker 1 says "Choose a player" (no silent switch to the default players, B127). **Contract, until Free agents makes it club-confirmed:** a countdown that has run out shows "Out of date", never "Free agent" (only a typed 0 is "Free agent"); My estimated value then shows the months box empty with a note asking for the months left now, so a 0 is only ever typed on purpose (the estimate keeps counting 0 months until then, B136); the "show my contract" choice is cleared whenever a passport is saved under 18 or without a date of birth (e.g. an adult date corrected to the real, under-18 one; rule on the passport model, so every way of saving follows it), so it can't switch itself on at 18 (B137). "Data" says "No career entries" when there are none ("Declared" means entered by the player; the estimate still counts none as declared, B135). Plain page loads over any rate limit get a translated 429 page in the visitor's language (B130). |

## Asked to the client, waiting for his answer (rules for agents meanwhile)

| Asked | Question | Until answered, agents do this |
|---|---|---|
| 2026-12-22 | `requirements.md` section 8: "My estimated value" base values per league level, CFA francs, privacy (player + guardian only, no price for under-18s). Sent with test site link and logins | Keep the prototype base values in `config/estimated_value.php` (placeholders), CFA at 655.957, estimate private, no price for under-18s. |
| 2026-12-16 | Q15 AI features (video scoring, player ratings, AI video edit, AI scout, AI assistant): first version or after launch; AI account in the client's name, paid per use | Build no AI. Show these parts as "will come later", never made-up scores or ratings. Use rule-based tools where useful (like the offer checker), labelled as not AI. |
| 2026-12-21 | `requirements.md` section 7: which competitions/leagues matter, whether to pay for a live-scores data provider, who writes the news | News articles are written by admins only (no club or user posts); scores are entered by admins (`FootballMatch`); the Scores panel reads `App\Services\Scores` (`SCORES_PROVIDER=database`); the `api` provider stays a placeholder until the client picks a provider. Demo articles/matches carry an "Example" tag. |
| 2026-12-14 | Everything in `requirements.md` (domain, hosting, contact details, Cloudflare, email, Expo, Firebase, store accounts, legal texts) | Use the defaults in README "Defaults taken from the demo"; videos stay in private server storage until Cloudflare exists. |
