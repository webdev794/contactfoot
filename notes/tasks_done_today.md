# Tasks done

Only what was added to the website or app, in words for the client. Newest day on top. No tests, notes, tools or agent tracking here (those are in work_done.md, test.md, resume_notes.md).

## 2026-12-23 (Wednesday)

1. "Plans": the five plans with indicative prices (monthly or yearly). Members ask for a plan, or gift Player Pro to their child or to an adult player. No payment yet.
2. "Free agents": verified clubs find adult players who are free or whose contract ends soon, once the player's club has confirmed it. No under-18s.
3. "Administration" (Contactfoot team only): verify or refuse clubs and academies, check agent and coach licences, photographer and sponsor profiles (each refusal with a reason the member sees), and suspend or reactivate accounts. Every decision is recorded.
4. "Scholarships": verified clubs and academies post their own scholarships (and edit, close or reopen them). Players see them marked "Posted by" the club and track them; their list shows "Deadline in N days" reminders.
5. Safety fixes: the scam warnings catch more disguised money requests and give fewer false warnings on normal football texts, and the Home page opens correctly in the /ContactFoot folder.

**To test today's pages** (password for all: `password`; full login list under 2026-12-14):
- Any visitor: Plans (switch Monthly / Yearly, read the plans).
- coach@example.com: "Choose" on Coach Pro, then "Cancel my request".
- guardian@example.com: "Gift Player Pro" to the child Kofi.
- test@example.com: Player Pro shows "Your plan". minor@example.com: under 18, can't ask for a plan.
- club@example.com: Data › Free agents (list, star, Contact); in "Contract confirmations", confirm or reject Jean Mukendi.
- jean.mukendi@example.com: waits for his club to confirm. grace.wanjiru@example.com: listed as a free agent.
- test@example.com: Data › Free agents shows his own status (his club is not on Contactfoot yet).
- admin@example.com: Administration › Verifications (Étoile de Kribi, Karim Benali's licence, coaches, photographers and sponsors are waiting) and Accounts (find, suspend, reactivate).
- newclub@example.com: after the admin refuses Étoile de Kribi, the reason shows in the bell and on "My posted offers". agent@example.com: the licence badge on "Licensed agents" after the admin's check.
- club@example.com: Scholarships › "Our scholarships" (Maple Crest University, tracked by 2 players): post, edit, close, reopen. academy@example.com: Silver Pine College. newclub@example.com: not verified yet, sees why it can't post. awa.diallo@example.com: tracks Maple Crest University (reminders).

## 2026-12-22 (Tuesday)

1. "My estimated value": private value estimate; no price for under-18s.
2. Dates in another year show the year.
3. "Compare players": clubs compare up to 3 players.
4. "Compare offers": compare up to 3 offers, with scam warnings.
5. "FIFA training rewards": what training clubs get from a transfer.

**To test today's pages** (password for all: `password`; full login list under 2026-12-14):
- test@example.com: Data › My estimated value (change league level, playing time, contract months).
- guardian@example.com: My estimated value, then the child Kofi Mensah (no price shown).
- minor@example.com: under 18, no price.
- club@example.com: Data › Compare players. test@example.com: the same page shows his own column.
- Any visitor: Data › Compare offers (tick "I am asked for money" on an offer). ward@example.com: under-18 view.
- Any visitor: Data › FIFA training rewards (change the fee and the clubs' ages). test@example.com: "Fill in from "My career"".

## 2026-12-21 (Monday)

1. Settings and sign-in pages now in all 8 languages (Arabic right-to-left), with the ContactFoot logo.
2. Report buttons: the reason must be chosen (none preselected).
3. Safer parent links: only real safety reports can put a link on hold.
4. "News and scores" page: news by the Contactfoot team (section tabs, article pages, official sources) and match scores (live, results, upcoming in your time zone); examples marked "Example".
5. "Trial days" page: verified clubs post open trial days; players register or withdraw (under-18s only with a linked parent, who is told); clubs see and message registered players; scam texts refused.
6. "Women's football" page: women's offers, players (names for verified clubs only), coaches, trial days and news in one place.
7. Clubs can't message players through an offer or trial day hidden for asking money.

**To test today's pages** (password for all: `password`; full login list under 2026-12-14):
- Any visitor: Football › News and scores; switch language to Arabic or French.
- test@example.com: Settings (profile, password) in another language; Report in Messages (choose a reason).
- club@example.com or academy@example.com: Football › Trial days (post one, see registered players, message, cancel).
- test@example.com: register and withdraw on a trial day. ward@example.com: register (parent guardian@example.com gets the bell). minor@example.com: refused (no linked parent).
- Any visitor, then club@example.com: Football › Women's football (club sees player names). salma.benjelloun@example.com: women's coach.

## 2026-12-18 (Friday)

1. "Community" page: posts, likes and reports; under-18s can't post; scam posts warned or hidden.
2. "Messages": shows the photo studio's name in bookings.
3. Parents with a linked child can book photographers, message and post without a date of birth.
4. "Sponsors" page: sponsor programmes, apply (parents for under-18s), sponsor profiles, pack requests (no payment yet).
5. "Parent or guardian" in "My passport": under-18s link a parent by email; the parent accepts or declines.
6. Safer parent links: no requests between children, no hidden phone numbers in names.
7. Scam warning now in all 8 languages and catches disguised phone numbers and links.

**To test today's pages** (password for all: `password`; full login list under 2026-12-14):
- test@example.com (player): Community (post, like, report).
- academy@example.com: posts as Académie Horizon.
- minor@example.com (under 18): reads and likes, can't post.
- guardian@example.com (parent of a 15-year-old): book a photographer, post in Community, apply to a sponsor for the child.
- parent@example.com (Aminata Sow): has a request from minor@example.com in the bell and on Home; accept or decline in "My passport".
- sponsor@example.com (Sahel Telecom): Sponsors (own profile, applications received); press "Message" on an application to start the conversation, which then appears in Messages.

## 2026-12-17 (Thursday)

1. "My posted offers" page for clubs and academies: post an offer (trial, contract, academy place or coaching job) with a warning if the text looks like a scam, save drafts, edit, close or reopen offers, see each offer's applicants with their match, change their status (the player and their parent get a notification) and message them. Clubs waiting for verification can prepare drafts but not publish. Players now see the club's description on Opportunities.
2. "Contactfoot Protect" page: the four safety rules, report a scam, a fake agent or club (anonymously if wanted), check an agent's name, follow your own reports, check a suspicious message or offer (automatic rule-based check, not AI) and where to get help.
3. "Licensed agents" page: a directory of the agents registered on Contactfoot (country, languages, specialities, licence number), with filters, a Contact button that opens a conversation in Messages (not for under-18s) and a Report button; agents fill in their own profile. Licences are shown as "declared, not checked" until the Contactfoot team checks them, with a link to FIFA's official directory.
4. "Coaches" page: a directory of the coaches who chose to appear (country, licence, speciality, languages, available or currently employed), with filters, a Message button that opens a conversation in Messages (not for under-18s) and a Report button; coaches show or hide themselves from the page or from "My passport". Licences are shown as "declared, not checked" until the Contactfoot team checks them.
5. "For clubs" page: verified clubs and academies search players (position, region, country, men's/women's football, age, with video), watch their videos, keep a shortlist, invite a player to a trial (the invitation arrives in Messages; under-18s only through their parent), keep private scouting notes and follow their own academy players. Players choose in "My passport" whether clubs can find them; contact details and date of birth are never shown.
6. "Photographers" page: a directory of match photographers and video makers (country, services, delivery time, declared rates) with filters, a "Book" button that sends the request through Messages (under-18s ask their parent) and a Report button; photographers create and show/hide their own profile and can ask for "Photographer Pro" (no payment for now).

**To test today's pages** (password for all: `password`; full login list under 2026-12-14):
- club@example.com (verified club): My space › My posted offers (post, close/reopen, applicants, Message).
- newclub@example.com (club waiting for verification): drafts only.
- awa.diallo@example.com (player): the bell after the club changes her application's status.
- test@example.com (player): Contactfoot Protect (send a report, My reports); agent name to check: Karim Benali. Guests can open the page too.
- agent@example.com (agent, Karim Benali): Licensed agents (edit his profile); test@example.com contacts him; ward@example.com (15) sees why she can't.
- club@example.com: For clubs (search, shortlist, Invite to trial, notes, My academy); youssef.elidrissi@example.com sees the invitation in Messages.
- photographer@example.com (Studio Lagune Sport): Photographers (own profile, Photographer Pro request); test@example.com or club@example.com books him.
- coach@example.com (coach, Moussa Traoré): Coaches (hide/show himself; My passport: status and "show my profile"); test@example.com or club@example.com sends him a message.

## 2026-12-16 (Wednesday)

1. "Virtual trials" page: verified clubs post free filmed trials; players send a video for each exercise, clubs watch them and shortlist or decline (under-18s need a linked parent). Home counts the trials sent; AI scoring of the videos will come later.
2. Offers and virtual trials now only accept players within their age range; others still see them, with a clear message ("This offer is for players aged 18–23").
3. "Training" page: six short lessons (football CV, scouting video, spotting scams, trials, contracts, recovery) with a quiz each; everyone can read them, signed-in members save their progress and earn the "Contactfoot Ready" badge on their passport. Home shows the training progress, and tells players when no open offer fits their age yet.
4. "Scholarships" page: the five steps to a sports scholarship in the USA and Canada, open scholarships (demo universities for now) and a private list where players follow their applications and their status.
5. "Messages" page: a protected inbox where players talk with clubs (from an application or a virtual trial), agents, coaches and photographers; only verified clubs can write first to under-18s and their parent reads a copy; block or report a conversation, warnings on suspicious messages; Home and the bell show new messages.

**To test today's pages** (password for all: `password`; full login list under 2026-12-14):
- test@example.com (player): Virtual trials, Training, Scholarships, Messages.
- club@example.com (verified club): Virtual trials (post a trial, review sent trials), Messages.
- ward@example.com (player, 15) and guardian@example.com: Académie Horizon trial; the guardian reads the ward's messages.

## 2026-12-15 (Tuesday)

1. "Opportunities" page: offers from verified clubs with filters, match score, save, apply (with video), report, My applications, player card, latest offers and a scam-warning checker. Home now shows real numbers and recommended offers.
2. Home adapted to each account: clubs and academies see their open offers and applications, admins the clubs and reports to check, agents, scouts, photographers and sponsors the latest offers. Clubs get a bell notification for each new application.
3. "My passport" page: players and coaches fill in their passport (name, position, foot, date of birth, height, countries, club, introduction, video link; coaches: licence, speciality, languages, availability) and see how complete it is, with links to what is missing.
4. "My career" page: players list their clubs, academies, national team call-ups and awards with matches, goals and assists, edit or delete them, and ask for a check; each entry shows if it is declared, checked at a trial day or confirmed by the club. The passport now asks for confirmation before saving a date of birth under 18.
5. "Video studio" page: players and coaches upload their match videos (MP4, MOV, WebM), watch them, rename them, choose who can watch them and delete them; My passport can also change who sees each video or delete it. Videos of players under 18, or without a date of birth, are never public. Tagging, clips and the AI video edit will come later.

## 2026-12-14 (Monday)

1. Database with safety rules (verified clubs only, free trials, under-18s only via a guardian, no public videos of minors), match score and demo data.
2. Website frame: menu, 8 languages (Arabic right-to-left), notifications, sign-in / sign-up, account popup, footer, "coming soon" pages.
3. Home page layout.
4. All 8 account types at sign-up; unverified clubs' offers are hidden.
5. Language kept at sign-in; works on phones.
6. Live on the test server: https://testcaresortwork.co.in/ContactFoot/ (**Sign in**, top right). Password for all: `password`
   - test@example.com: Player
   - coach@example.com: Coach
   - club@example.com: Verified club
   - newclub@example.com: Club awaiting verification
   - academy@example.com: Academy
   - agent@example.com: Agent
   - scout@example.com: Scout
   - photographer@example.com: Photographer
   - sponsor@example.com: Sponsor
   - admin@example.com: Admin
   - minor@example.com: Player, 16, no guardian
   - ward@example.com: Player, 15, with guardian
   - guardian@example.com: Guardian

## 2026-12-11 (Friday)

1. Created the website and Android/iPhone app projects.
2. Set up the database.
