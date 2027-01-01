# Project Agent Context

## Runtime tooling

- Always use Laravel Herd as the default PHP runtime for this project.
- Run PHP commands through `herd php` (for example, `herd php artisan test`).
- Run Composer commands through `herd composer`.
- Do not use the XAMPP PHP executable, even if it appears first on the system `PATH`.
- This project is isolated to Herd PHP 8.4 and requires PHP 8.4.1 or newer.

## Mandatory phase-progress continuity

- Treat the existing Phase 0–10 documents under `docs/tidypos-plan/` and `docs/engineering-roadmap.md` as the authoritative progress record across sessions and context resets.
- Re-read `docs/engineering-roadmap.md` and the active phase document before starting or resuming implementation.
- Update the relevant phase document immediately after every meaningful implementation batch, verified test result, decision, discovery, blocker, or scope change; do not defer documentation until the end of a session.
- Record exact evidence where available, including command/test names, pass counts, dates, and known limitations. Never mark an item complete based on inference or unverified foundational work.
- Keep the master roadmap's current Phase 0–10 checkpoint synchronized with the detailed phase files whenever phase status or a completion gate changes.
- Verify each documentation edit persisted by re-reading the file or reviewing the Git diff before proceeding.
- Before moving to the next phase, explicitly record the current phase's gate status and every unresolved exception. Do not begin a later phase until the user authorizes it and the transition is documented.
- After any context reset or handoff, use these tracked documents—not conversational memory—as the source of truth, then immediately record new progress as work continues.
