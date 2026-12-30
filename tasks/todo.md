# Task List: `epic-3-curriculum-obe` (`RQAT-3`)

## Task 1: Schema + Comparative CHED-vs.-HEI Curriculum Builder (`RQAT-17`)
- **Description:** Add `004_epic3_curriculum_obe.sql` and `CurriculumService` to store semester prospectuses, separate institutional courses (`STP 1-8`), verify `36u` New GE, `8u` PATHFIT, `6u` NSTP, Peace/IP, `BSCS`/`BSIS`/`BSEMC` PSG rules + `70%`/`80%` OJT thresholds, and validate prerequisite/corequisite chains.
- **Acceptance criteria:**
  - [x] `004_epic3_curriculum_obe.sql` applies cleanly on `actscolleges_rqat_test` and `actscolleges_rqat_dev`.
  - [x] `CurriculumService::evaluateCurriculum()` accurately verifies GE, PATHFIT, NSTP, Peace/IP, institutional exclusion, PSG clusters, and prereq/coreq chains.
  - [x] `CurriculumValidationTest` passes (RED -> GREEN).
- **Dependencies:** None
- **Files likely touched:** `sql/migrations/004_epic3_curriculum_obe.sql`, `src/Domain/CurriculumService.php`, `tests/Unit/CurriculumValidationTest.php`
- **Estimated scope:** Medium (3 files)

## Task 2: `1:1`/`1:3` Contact-Hour & Master Classroom Utilization Calculator (`RQAT-18`)
- **Description:** Implement `UtilizationService` to compute `1 Lec = 1 hr/wk` (`18 hrs/sem`) and `1 Lab = 3 hrs/wk` (`54 hrs/sem`), reject `PATHFIT` Lab or `3 Lec`, flag `< 5` hrs/wk on `2 Lec + 1 Lab`, detect room/time conflicts across `EXISTING` + `INCOMING` cohorts, and export CSV schedules.
- **Acceptance criteria:**
  - [x] `PATHFIT` with `lab_units > 0` or `lec_units >= 3` is rejected.
  - [x] Courses below `(1 * Lec + 3 * Lab)` contact hrs/wk are flagged.
  - [x] Overlapping room schedules and capacity overruns are detected; CSV export returns valid rows.
  - [x] `ContactHourUtilizationTest` passes (RED -> GREEN).
- **Dependencies:** Task 1
- **Files likely touched:** `src/Domain/UtilizationService.php`, `tests/Unit/ContactHourUtilizationTest.php`
- **Estimated scope:** Small (2 files)

## Checkpoint: After Tasks 1-2
- [x] `check-fast.ps1` passes (`finding_count: 0`)
- [x] `tests/run.php` passes with zero regressions

## Task 3: 4-Year OBTLP Tracker, 6-Deliverable OBE/ISA & IPR Manual Builder (`RQAT-19`, `RQAT-20`)
- **Description:** Implement `ObeIprService` for Course-to-PO (`I/P/D`) mapping, `Years 1-4` OBTLP completeness (with explicit rollout override), 6 program-specific OBE/ISA deliverables (blocking shared generic Assessment/CQI drafts across programs), and BOT-approved IPR Manual verification.
- **Acceptance criteria:**
  - [x] `GP` OBTLP evaluation requires `Years 1-4` complete, PO-mapped, rubric-backed, signed, and title-matched unless an explicit override note is logged.
  - [x] Shared `drive_url` or `content_fingerprint` on `PROGRAM_ASSESSMENT_SYSTEM` or `PROGRAM_CQI_MANUAL` across programs is flagged.
  - [x] IPR Manual checks BOT resolution, President signature, clean TOC, disclosure forms, and open-source/CC rules.
  - [x] `ObtlObeIprTest` passes (RED -> GREEN).
- **Dependencies:** Task 1
- **Files likely touched:** `src/Domain/ObeIprService.php`, `tests/Unit/ObtlObeIprTest.php`
- **Estimated scope:** Small (2 files)

## Task 4: `/curriculum` HTTP Controller, Routes, Nav Link & E2E Tests
- **Description:** Wire `CurriculumController`, `/curriculum*` routes in `public/index.php`, primary nav link in `LayoutView.php`, and end-to-end HTTP tests in `CurriculumHttpTest`.
- **Acceptance criteria:**
  - [x] All `/curriculum*` GET/POST routes enforce auth, RBAC, and CSRF.
  - [x] `CurriculumHttpTest` passes (RED -> GREEN).
  - [x] `check-fast.ps1` (`finding_count: 0`), `migrate.php --env=dev`, and full `tests/run.php` pass.
- **Dependencies:** Tasks 1-3
- **Files likely touched:** `src/Http/CurriculumController.php`, `public/index.php`, `src/Http/LayoutView.php`, `tests/Integration/CurriculumHttpTest.php`, `CONSTRAINTS.md`
- **Estimated scope:** Medium (5 files)

## Checkpoint: Final (After Task 4)
- [x] All unit and integration tests pass
- [x] `check-fast.ps1` passes with `0` lint errors and `finding_count: 0`
- [x] `CONSTRAINTS.md` test/assertion baseline updated and Jira `RQAT-3` (`RQAT-17`–`RQAT-20`) synced to `Done`
