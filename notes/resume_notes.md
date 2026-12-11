# Resume notes

Written by Claude when work stops (end of day, session limit close, user stops agents).
Newest entry on top. Each entry says: where we stopped, what is half-done, what to do first next time, and time estimate.

How to resume: open the project and tell Claude "read notes/resume_notes.md and continue".

---

## 2026-12-11 — end of day (setup finished)

**State:** clean. Everything committed and pushed (`5c39faa` on `main`). No agents running, nothing half-done.

**Done today:** project setup only — see `work_done.md` section 0.

**Start next session (Monday) with:**
1. Run `. .\dev-shell.ps1`; check `notes/questions.md` for answers from the owner.
2. Phase 1, weeks 1–2: final data model (14 tables from the spec) as Laravel migrations + models.
3. Wire `packages/shared` into both `backend` and `mobile` (npm workspaces or path alias).
4. Install Sanctum for the app API; add roles to users.

**Blocked by owner:** nothing yet. Q2 (sign-in method) is needed before sign-in work starts.

**Time estimate:** Phase 1 (version 1) ≈ 16 weeks for a 6-person team per the spec; with Claude doing most coding, plan per task in `work_done.md`.
