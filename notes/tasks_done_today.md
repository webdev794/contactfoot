# Tasks done

Only what was added to the website or app, in words for the client. Newest day on top. No tests, notes, tools or agent tracking here (those are in work_done.md, test.md, resume_notes.md).

## 2026-12-18 (Friday)

1. "Community" page: a feed of tips, questions, results and announcements with category tabs, likes and a Report button. Anyone can read it; signed-in members post (verified clubs post under the club's name). Under-18s can read and like but not post, and nobody can contact anyone from a post. Posts that look like a scam show a warning, and posts reported for asking money or putting a minor at risk are hidden until the Contactfoot team checks them.
2. "Messages" now shows the photo studio's name in booking conversations.
3. Parents and guardians with a linked child (consent given) can now book photographers, use "Messages" and post in "Community" without entering their own date of birth.
4. "Sponsors" page: sponsors' programmes (kit, mobile data, free plans) that adult players apply to, while a parent applies for an under-18 child (the sponsor only sees the parent); sponsors manage their own profile, see applications and reply in "Messages". Brands and the diaspora can ask for a sponsor pack (no payment for now). Money requests and contact details are refused in sponsor profiles.
5. "Parent or guardian" in "My passport": a player or coach under 18 asks a parent to link to their account by email; the parent accepts from their own account (confirming they are the parent and 18 or over) or declines. Once linked, the under-18 can apply to offers, clubs' replies go to the parent too, and the parent can act for the child (Sponsors, Photographers). Either side can end the link, and the child can report it, which puts it on hold until Contactfoot checks it.
6. More safety for parent links: under-18s never receive parent requests from other children, names hiding a phone number or app are not shown in a request, and an account can't switch its email to one that has a waiting request.
7. The automatic scam warning now also reads Spanish, Portuguese, German, Russian, Chinese and Arabic, and catches phone numbers, messaging apps and links written in disguised ways (still a rule-based check, not AI).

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
