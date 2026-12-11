# Testing log and bugs

For testers (human or Claude's tester agent). After **every** finished task, test:
1. the task itself, and
2. the **linked features** that the new code could affect (see the map below), not only the new screen.

Add bugs to **Open bugs**. When fixed, move them to **Fixed bugs** with the commit and re-test date.

---

## How to write a bug

```
### B<number>. <short title>
- Found: <date> by <name> · Task: <work_done.md item> · Where: web / Android / iPhone / API
- Steps: 1. … 2. … 3. …
- Expected: …
- Actual: …
- Severity: blocker / major / minor
- Screenshot/log: <path or link>
```

---

## Linked features map (what to re-test when something changes)

| If this changes… | …also re-test |
|---|---|
| Sign-in, roles, users table | Every page's access rules, guardian link, admin console, API tokens in the app |
| Player / coach passport | Completeness score, public share card, match score, apply (attached video) |
| Media upload / visibility | Passport, public card (only public media), applications, minors' media never public |
| Offers / offer form | Offers board filters, match score ranking, saved offers, club dashboard, publishing rules (verified club + free-trial declaration + deadline) |
| Applications / status | Club applicant list, player tracker, notifications, under-18 → guardian rule, one application per offer |
| Club verification | Club can't publish before approval, admin queue, audit log |
| Reports / admin actions | Offer hidden when reported for money, audit log, rate limit |
| Translations (fr/en) | Both languages on changed screens, web and app |
| Shared package (`packages/shared`) | Both web and app build and type-check |
| Database migrations | `php artisan migrate:fresh` works; release tar still excludes `.sqlite` and `.env` |
| Anything | Website build (`npm run build`), PHP tests (`php artisan test`), app type-check (`npx tsc --noEmit`) |

---

## Open bugs

_None yet._

## Fixed bugs

_None yet._

## Test runs

| Date | Task tested | Linked areas re-tested | Result | Tester |
|---|---|---|---|---|
| 2026-12-11 | Project setup | Web build, migrations (SQLite), release tar contents | Pass | Claude |
