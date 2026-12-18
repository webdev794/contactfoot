# Questions and tasks for the project owner

Only **pending** questions and things for you to do. Each has Claude's suggestion and a place for your answer.
When answered, Claude moves it to `decisions.md` (with your answer and the date).

Status: **open** = waiting for you · **blocking** = work on that part is stopped until answered

---

### Q21. Email for the guardian link (open, 2026-12-18)
The site sends no email yet, so nobody checks that the person accepting a guardian request really owns that email. A child could open a second account with the parent's email and accept his own request. The tick box, reports and "on hold" limit this, but don't stop it.
**Suggestion:** turn on email checking: the invitation is sent by email and a new account must confirm its email before it can accept. On the test server we can use the hosting's own mailbox (e.g. no-reply@testcaresortwork.co.in): you create it in the hosting panel and give me its SMTP details (put the password only in `LOGINS.private.md`). For the live site, the client's domain email later.
Answer:
