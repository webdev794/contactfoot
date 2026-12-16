# Questions and tasks for the project owner

Only **pending** questions and things for you to do. Each has Claude's suggestion and a place for your answer.
When answered, Claude moves it to `decisions.md` (with your answer and the date).

Status: **open** = waiting for you · **blocking** = work on that part is stopped until answered

---

### Q14. Video upload size on the test server (open, not blocking) — 2026-12-15
Video studio keeps videos on the server (private folder) until the client's Cloudflare account exists. The site allows 100 MB per video, but PHP on the host may allow less. Also: how much disk space does the host have for videos (at most 20 videos × 100 MB per player)?

**Suggestion:** on the test server, in cPanel ("MultiPHP INI Editor" or "Select PHP Version › Options"), set `upload_max_filesize` and `post_max_size` to `110M`. Check the disk space in cPanel's home page; a few GB is enough for testing. On the live site, use the client's Cloudflare account so videos don't fill the hosting.

Answer:
