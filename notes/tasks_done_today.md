# Tasks done

Only what was added to the website or app, in words for the client. Newest day on top. No tests, notes, tools or agent tracking here (those are in work_done.md, test.md, resume_notes.md).

## How to test (always current)

Open https://testcaresortwork.co.in/ContactFoot/ and click **Sign in** (top right). The password for every account below is `password`. It is demo data, so feel free to change anything.

| Email | Account | What to try |
|---|---|---|
| test@example.com | Player, 21 | **Opportunities:** filter, save, apply (an under-18 academy offer shows the age message). **My passport:** edit it. **My career:** add a season. **Video studio:** upload a video. **Virtual trials:** send the FC Rivière-Nord trial with a video per exercise. **Training:** answer the quizzes for the badge. **Scholarships:** track one and change its status. **Messages:** reply to the club and the agent. |
| club@example.com | Verified club (opens in French) | **Home:** open offers and applications. **Virtual trials:** post a trial, watch the trials players sent, shortlist or decline. **Messages:** talk with applicants. |
| academy@example.com | Academy | Same as a club; reviews ward's Académie Horizon trial. |
| newclub@example.com | Club awaiting verification | Its offers and trials are not shown to players; it cannot post a trial. |
| coach@example.com | Coach | **My passport** (licence, languages), apply to coach offers, **Training**. |
| ward@example.com | Player, 15, with guardian | **Virtual trials:** send the Académie Horizon trial (offers start at 16, so Apply shows the age message). **Messages:** write to the club. |
| guardian@example.com | Guardian of ward | **Messages:** reads the ward's conversation with the club (cannot write; can block or report). Gets a bell when the club decides on the ward's trial. |
| minor@example.com | Player, 16, no guardian | Cannot apply, send a trial or be contacted until a guardian is linked; videos never public. |
| admin@example.com | Admin | **Home:** clubs and reports to check. |
| agent@example.com, scout@example.com, photographer@example.com, sponsor@example.com | Agent, Scout, Photographer, Sponsor | **Home** with the latest offers; **Messages** (agent and photographer have a conversation with the player). |

Tips: change the language at the top right (8 languages; Arabic reads right to left) and try it on a phone too. Pages not built yet show "Coming soon".

## 2026-12-16 (Wednesday)

1. Virtual trials page: verified clubs post free filmed trials; players send a video for each exercise, clubs watch them and shortlist or decline (under-18s need a linked parent). Home counts the trials sent; AI scoring of the videos will come later.
2. Offers and virtual trials now only accept players within their age range; others still see them, with a clear message ("This offer is for players aged 18–23").
3. Training page: six short lessons (football CV, scouting video, spotting scams, trials, contracts, recovery) with a quiz each; everyone can read them, signed-in members save their progress and earn the "Contactfoot Ready" badge on their passport. Home shows the training progress, and tells players when no open offer fits their age yet.
4. Scholarships page: the five steps to a sports scholarship in the USA and Canada, open scholarships (demo universities for now) and a private list where players follow their applications and their status.
5. Messages page: a protected inbox where players talk with clubs (from an application or a virtual trial), agents, coaches and photographers; only verified clubs can write first to under-18s and their parent reads a copy; block or report a conversation, warnings on suspicious messages; Home and the bell show new messages.

## 2026-12-15 (Tuesday)

1. Opportunities page: offers from verified clubs with filters, match score, save, apply (with video), report, My applications, player card, latest offers and a scam-warning checker. Home now shows real numbers and recommended offers.
2. Home adapted to each account: clubs and academies see their open offers and applications, admins the clubs and reports to check, agents, scouts, photographers and sponsors the latest offers. Clubs get a bell notification for each new application.
3. My passport page: players and coaches fill in their passport (name, position, foot, date of birth, height, countries, club, introduction, video link; coaches: licence, speciality, languages, availability) and see how complete it is, with links to what is missing.
4. My career page: players list their clubs, academies, national team call-ups and awards with matches, goals and assists, edit or delete them, and ask for a check; each entry shows if it is declared, checked at a trial day or confirmed by the club. The passport now asks for confirmation before saving a date of birth under 18.
5. Video studio page: players and coaches upload their match videos (MP4, MOV, WebM), watch them, rename them, choose who can watch them and delete them; My passport can also change who sees each video or delete it. Videos of players under 18, or without a date of birth, are never public. Tagging, clips and the AI video edit will come later.

## 2026-12-14 (Monday)

1. Database with safety rules (verified clubs only, free trials, under-18s only via a guardian, no public videos of minors), match score and demo data.
2. Website frame: menu, 8 languages (Arabic right-to-left), notifications, sign-in / sign-up, account popup, footer, "coming soon" pages.
3. Home page layout.
4. All 8 account types at sign-up; unverified clubs' offers are hidden.
5. Language kept at sign-in; works on phones.
6. Live on the test server: https://testcaresortwork.co.in/ContactFoot/ with test logins (see "How to test" at the top).

## 2026-12-11 (Friday)

1. Created the website and Android/iPhone app projects.
2. Set up the database.
