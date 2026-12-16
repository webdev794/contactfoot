# Questions and tasks for the project owner

Only **pending** questions and things for you to do. Each has Claude's suggestion and a place for your answer.
When answered, Claude moves it to `decisions.md` (with your answer and the date).

Status: **open** = waiting for you · **blocking** = work on that part is stopped until answered

---

### Q14. Video upload size on the test server (open, not blocking) — 2026-12-15
Video studio keeps videos on the server (private folder) until the client's Cloudflare account exists. The site allows 100 MB per video, but PHP on the host may allow less. Also: how much disk space does the host have for videos (at most 20 videos × 100 MB per player)?

**Suggestion:** on the test server, in cPanel ("MultiPHP INI Editor" or "Select PHP Version › Options"), set `upload_max_filesize` and `post_max_size` to `110M`. Check the disk space in cPanel's home page; a few GB is enough for testing. On the live site, use the client's Cloudflare account so videos don't fill the hosting.

Answer:

### Q15. AI features: service and budget (open, not blocking; to ask the client) — 2026-12-16
The demo shows AI in several places: scoring of virtual-trial and match videos, player ratings on My passport, the AI video edit in Video studio, the AI scouting agent and the AI assistant. None is built yet; the pages say "will come later" and show no made-up scores. The client must decide: (1) in the first version or later; (2) budget (AI services are paid per use); (3) accounts in his name, like the other services in `requirements.md`.

**Suggestion:** launch without AI scoring and ratings; add them after launch, once there are real videos to test on. Start with the cheapest useful one: the AI assistant (answers users' questions, a few dollars a month at the start). Video scoring needs a research task first and has the highest cost. Add these three questions to the next message to the client.

Answer:

### Q16. Age range on offers and virtual trials (open, not blocking) — 2026-12-16
Clubs set an age range (e.g. 18–23) on offers and trials, but today any player can still apply or send a trial outside it (a 15-year-old can send to an 18–23 trial).

**Suggestion:** players outside the range still see the offer, but Apply / Send is blocked with a clear message ("This offer is for players aged 18–23"). Matches what clubs expect and keeps under-18s out of adult trials.

Answer:
