# Tasks done

Only what was added to the website or app, in words for the client. Newest day on top. No tests, notes, tools or agent tracking here (those are in work_done.md, test.md, resume_notes.md).

## 2026-12-15 (Tuesday)

1. Opportunities page: offers from verified clubs with filters, match score, save, apply (with video), report, My applications, player card, latest offers and a scam-warning checker. Home now shows real numbers and recommended offers.
2. Home adapted to each account: clubs and academies see their open offers and applications, admins the clubs and reports to check, agents, scouts, photographers and sponsors the latest offers. Clubs get a bell notification for each new application.
3. My passport page: players and coaches fill in their passport (name, position, foot, date of birth, height, countries, club, introduction, video link; coaches: licence, speciality, languages, availability) and see how complete it is, with links to what is missing.
4. My career page: players list their clubs, academies, national team call-ups and awards with matches, goals and assists, edit or delete them, and ask for a check; each entry shows if it is declared, checked at a trial day or confirmed by the club. The passport now asks for confirmation before saving a date of birth under 18.
5. Video studio page: players and coaches upload their match videos (MP4, MOV, WebM), watch them, rename them, choose who can watch them and delete them; My passport can also change who sees each video or delete it. Videos of players under 18, or without a date of birth, are never public. Tagging, clips and the AI edit are marked "coming soon".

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
