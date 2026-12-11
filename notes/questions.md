# Questions and requirements for the project owner

Claude writes here whenever it needs a decision, an account, a file or information from you.
Answer under each question (or just tell Claude in chat); answered items move to **Answered** with the date.

Status: **open** = waiting for you · **blocking** = work on that part is stopped until answered

---

## Open

### Q1. Launch countries for version 1 — open
Which countries does version 1 launch in (e.g. Côte d'Ivoire, Senegal, Cameroon, Mali…)?
Needed for: country lists, phone number formats, currency display (CFA franc / euro), legal review.
Answer:

### Q2. Sign-in method — open, blocking before week 3 (sign-in work)
Phone code (SMS), email, or both? SMS costs money per message and differs by country; the spec suggests offering email too.
Answer:

### Q3. Who verifies clubs and handles reports? — open
Name(s) of the Contactfoot staff who get admin accounts.
Answer:

### Q4. Any phase 2 page needed in version 1? — open
Version 1 = Home, Opportunities, My passport, My career, Club posted offers, Report, Admin. Should anything else (e.g. Messages, Agents) move in?
Answer:

### Q5. Prototype ownership — open
The spec notes the prototype is hosted in an account outside this organisation. Please confirm you own the name "Contactfoot", the design and the texts.
Answer:

### Q6. Domain and shared host details — open, blocking before first live deploy
- Domain name for the website (and for the API the app calls, e.g. `api.yourdomain.com` or same domain).
- Hosting provider, and whether it has SSH access (needed to run `php artisan migrate`; without SSH we add another way).
- PHP version available on the host (needs 8.3 or newer, 8.4 preferred).
Answer:

### Q7. Accounts to create — open, needed later
| Account | Needed for | When |
|---|---|---|
| Cloudflare (Stream) | Video upload and playback | Weeks 3–6 (video upload) |
| Expo (expo.dev) | Building Android/iPhone apps, push notifications | When first sharing the app |
| Firebase project | Android push notifications | Weeks 7–10 |
| Google Play Console ($25 once) | Publishing Android app | Before launch |
| Apple Developer ($99/year) | iPhone app, TestFlight | Before iPhone testing |
| Email sending service (e.g. Brevo, Mailgun, or host's SMTP) | Sign-up and status emails | Weeks 7–10 |
Answer (which exist already, who owns them):

### Q8. App identity — open
- App name in the stores (e.g. "Contactfoot").
- Package ID, e.g. `com.contactfoot.app` (cannot be changed after the first store release).
- Logo / icon files, brand colours (or should we take them from the prototype?).
Answer:

---

## Answered

| Date | Question | Answer |
|---|---|---|
| 2026-12-11 | Stack | Laravel + Inertia + React (web), Expo (Android/iPhone) |
| 2026-12-11 | Database | SQLite; deploy by uploading and extracting a tar on shared hosting |
| 2026-12-11 | Where tools live | Everything on E: drive |
| 2026-12-11 | Git | Push to github.com/webdev794/contactfoot at end of day |
