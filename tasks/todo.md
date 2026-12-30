# Task List: `epic-10-existing-findings-seeder` (`RQAT-48`)

## Task 1: Curated Existing Findings Fixture + `ExistingFindingsSeeder` + Tests (Stories 10.1–10.4)
- **Description:** Extract real `BSCS`, `BSEMC`, and `BSIS` applications, Part I/II evaluation findings, Drive links, and `ACTS-2026-LTR-001`..`012` PIC mappings into `scripts/fixtures/existing_rqat_seed.json`, implement `App\Domain\ExistingFindingsSeeder`, wire it into `scripts/seed.php`, and verify idempotency + zero-leak audit via `ExistingFindingsSeederTest`.
- **Acceptance criteria:**
  - [x] `BSCS` (Lead), `BSEMC` (Sibling), and `BSIS` (Sibling) applications seed under `IICT`.
  - [x] `rqat_evaluations`, `capa_findings`, and `instrument_responses` populate with Part I/II citations, Drive URLs, and PIC officer mappings.
  - [x] Repeat run produces identical row counts (zero duplicates) and preserves user updates.
  - [x] `ExistingFindingsSeederTest` passes (RED -> GREEN).
  - [x] `check-fast.ps1` (`finding_count: 0`), `seed.php --env=dev`, and full `tests/run.php` pass.
- **Verification:**
  - [x] Run `powershell -NoProfile -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
  - [x] Run `php c:\2026RQAT\portal\scripts\seed.php --env=dev`
  - [x] Run `php c:\2026RQAT\portal\tests\run.php`
- **Dependencies:** None
- **Files likely touched:** `scripts/fixtures/existing_rqat_seed.json`, `src/Domain/ExistingFindingsSeeder.php`, `scripts/seed.php`, `tests/Integration/ExistingFindingsSeederTest.php`, `CONSTRAINTS.md`
- **Estimated scope:** Medium (5 files)

## Checkpoint: Final (After Task 1)
- [x] All unit and integration tests pass
- [x] `check-fast.ps1` passes (`finding_count: 0`)
- [x] `CONSTRAINTS.md` updated, committed & pushed to `origin/main`, and Jira `RQAT-48` (`RQAT-50`–`RQAT-53`) + Sprint 2 synced to `Done`
