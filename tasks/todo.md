# Task List: `epic-7-capa-resubmission` (`RQAT-7`)

## Task 1: Schema + Post-RQAT CAPA & Gate C Engine (Stories 7.1–7.4)
- **Description:** Add `008_epic7_capa_resubmission.sql` and `CapaResubmissionService` for RQAT finding ingestion & atomic `F-01`..`F-NN` decomposition with Part I/II citations & errata notes, per-PIC directives (`ACTS-YYYY-LTR-NNN`) & `Draft -> Signed -> GDrive` Attachment A tracking, staging/link hygiene checks, pre-filled Evaluation Instrument exporter, and Mock RQAT Walkthrough + Gate C Hardening Report.
- **Acceptance criteria:**
  - [x] `008_epic7_capa_resubmission.sql` applies cleanly on `test` and `dev`.
  - [x] `CapaResubmissionService` enforces `Draft -> Signed -> GDrive` ordering, flags overdue items & 0-byte/unverified-viewer staging errors, and blocks `exportResubmissionPacket()` when any Gate C or mock-walkthrough blocker remains open.
  - [x] `CapaResubmissionTest` passes (RED -> GREEN).
- **Verification:**
  - [x] Run `php c:\2026RQAT\portal\tests\run.php` (`CapaResubmissionTest`)
- **Dependencies:** None
- **Files likely touched:** `sql/migrations/008_epic7_capa_resubmission.sql`, `src/Domain/CapaResubmissionService.php`, `tests/Integration/CapaResubmissionTest.php`
- **Estimated scope:** Medium (3 files)

## Task 2: `/capa` HTTP Controller, Routes, Nav Link & E2E Tests
- **Description:** Wire `CapaController`, `/capa*` routes in `public/index.php`, primary nav link in `LayoutView.php`, and end-to-end HTTP tests in `CapaHttpTest`.
- **Acceptance criteria:**
  - [x] All `/capa*` GET/POST routes enforce auth, RBAC, and CSRF.
  - [x] `CapaHttpTest` passes (RED -> GREEN).
  - [x] `check-fast.ps1`, `migrate.php --env=dev`, and full `tests/run.php` pass.
- **Verification:**
  - [x] Run `powershell -NoProfile -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
  - [x] Run `php c:\2026RQAT\portal\scripts\migrate.php --env=dev`
  - [x] Run `php c:\2026RQAT\portal\tests\run.php`
- **Dependencies:** Task 1
- **Files likely touched:** `src/Http/CapaController.php`, `public/index.php`, `src/Http/LayoutView.php`, `tests/Integration/CapaHttpTest.php`, `CONSTRAINTS.md`
- **Estimated scope:** Medium (5 files)

## Checkpoint: Final (After Task 2)
- [x] All unit and integration tests pass
- [x] `check-fast.ps1` passes (`finding_count: 0`)
- [x] `CONSTRAINTS.md` updated, committed & pushed to `origin/main`, and Jira `RQAT-7` (`RQAT-33`–`RQAT-36`) synced to `Done`
