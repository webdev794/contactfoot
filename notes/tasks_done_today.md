# Tasks done

Only what was added to the website or app, in words for the client. Newest day on top. No tests, notes, tools or agent tracking here (those are in work_done.md, test.md, resume_notes.md).

## 2026-12-14 (Monday)

1. Database: players, coaches, clubs, offers, applications, guardians, media, reports and an audit log, with the safety rules (verified clubs only, free-trial declaration, under-18s only through a guardian, no public videos of minors), the match score, and demo data matching the prototype.
2. Website frame: logo, full menu, 8 languages (Arabic right-to-left), notification bell with real notifications, sign-in / create-account popup, account popup (copy or erase my data), footer, "coming soon" pages for pages not built yet.
3. Home page layout.
4. All 8 account types from the demo (Player, Coach, Club, Academy, Agent, Scout, Photographer, Sponsor) at sign-up, with test logins; a club's offers hide automatically if it loses verification; players can always see offers they applied to.
5. Signing in keeps the language you are browsing in; on phones the Sign-in button is an icon; menu and notifications fit on phone screens.
6. The site is live on the test server https://testcaresortwork.co.in/ContactFoot/ with demo data. Click **Sign in** (top right); the password for every test login is `password`:
   - test@example.com / password `password`: Player (notifications, saved offer, 2 applications)
   - coach@example.com / password `password`: Coach
   - club@example.com / password `password`: Verified club, with applicants
   - newclub@example.com / password `password`: Club waiting for verification
   - academy@example.com / password `password`: Academy
   - agent@example.com / password `password`: Agent
   - scout@example.com / password `password`: Scout (site opens in German)
   - photographer@example.com / password `password`: Photographer
   - sponsor@example.com / password `password`: Sponsor
   - admin@example.com / password `password`: Admin (Administration menu)
   - minor@example.com / password `password`: Player aged 16 without a guardian (can't apply)
   - ward@example.com / password `password`: Player aged 15 with a guardian (can apply)
   - guardian@example.com / password `password`: Guardian of ward@example.com

## 2026-12-11 (Friday)

1. Created the website project (sign-in pages) and the Android/iPhone app project.
2. Set up the database.
