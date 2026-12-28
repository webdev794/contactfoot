# Questions and tasks for the project owner

Only **pending** questions and things for you to do. Each has Claude's suggestion and a place for your answer.
When answered, Claude moves it to `decisions.md` (with your answer and the date).

Status: **open** = waiting for you · **blocking** = work on that part is stopped until answered

---

## 1. Phone app photos to check (open, 2026-12-28)

Photos of the Android app on the test phone (Android 14 emulator, 360 dp wide; this morning's app, using the test site), in English. Ctrl+click a link to open the photo. The other languages are checked by Claude (see below).

- Home, English (signed in as test@): [01-home-en.png](../releases/phone-photos/2026-12-28/01-home-en.png)
- Opportunities (guest): [03-opportunities.png](../releases/phone-photos/2026-12-28/03-opportunities.png)
- Offers with match % (signed in): [04-offers-signed-in.png](../releases/phone-photos/2026-12-28/04-offers-signed-in.png)
- My space › My passport: [05-my-passport.png](../releases/phone-photos/2026-12-28/05-my-passport.png)
- Sign in (after "Apply"): [07-sign-in.png](../releases/phone-photos/2026-12-28/07-sign-in.png)
- Menu: [08-menu.png](../releases/phone-photos/2026-12-28/08-menu.png)
- Menu, account part (guest): [09-menu-account.png](../releases/phone-photos/2026-12-28/09-menu-account.png)
- Network › Licensed agents: [10-licensed-agents.png](../releases/phone-photos/2026-12-28/10-licensed-agents.png)
- No network (phone put in airplane mode on purpose, to show this screen): [11-offline.png](../releases/phone-photos/2026-12-28/11-offline.png)

Checked by Claude (other languages, nothing for you to read): Arabic Home ([02-home-ar.png](../releases/phone-photos/2026-12-28/02-home-ar.png)) and Arabic My passport ([06-my-passport-ar.png](../releases/phone-photos/2026-12-28/06-my-passport-ar.png)): texts correct and natural, right-to-left layout correct (tabs, header, page buttons and cards mirrored). The app's own texts are complete in all 8 languages (no missing or English-only text).

Known in these photos:
- Home shows "—" and "Contactfoot could not be reached" although the phone was online: the test site does not have the update with Home's numbers yet (the small update tar), so the app gets no numbers and shows its no-connection text. After the update, Home shows the numbers and no message. (The text should also not say "Check your connection" when the network is fine but the site answers with an error: added to worker B's list.)
- "Opportuniti…" is cut at the side (B253; worker B is fixing it).

**Suggestion:** look at them and tell me anything to change in the look. Photos of the final app follow after the end-of-day phone test.

Answer:
