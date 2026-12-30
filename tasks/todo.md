# Task List: `epic-8-gr-roadmap` (`RQAT-8`)

## Task 1: Schema + Longitudinal GP-to-GR Roadmap Engine (Stories 8.1–8.4)
- **Description:** Add `007_epic8_gr_roadmap.sql` and `GrRoadmapService` for Pre-Issuance commitment-to-contract conversions, annual rollout serial/insurance milestones, Year 3/4 GR Conversion Readiness Gate (`5,000` titles, `100%` Master's faculty, physical GPU lab, Capstone/OJT MOAs/AFS), and CQI closing-the-loop + `2-5%` research budget tracking.
- **Acceptance criteria:**
  - [x] `007_epic8_gr_roadmap.sql` applies cleanly on `test` and `dev`.
  - [x] `evaluatePreIssuanceGate()`, `evaluateAnnualRollout()`, `evaluateGrConversionReadiness()`, and `evaluateCqiLoop()` enforce all rules accurately.
  - [x] `GrRoadmapTest` passes (RED -> GREEN).
- **Dependencies:** None
- **Files likely touched:** `sql/migrations/007_epic8_gr_roadmap.sql`, `src/Domain/GrRoadmapService.php`, `tests/Integration/GrRoadmapTest.php`
- **Estimated scope:** Medium (3 files)

## Task 2: `/roadmap` HTTP Controller, Routes, Nav Link & E2E Tests
- **Description:** Wire `RoadmapController`, `/roadmap*` routes in `public/index.php`, primary nav link in `LayoutView.php`, and end-to-end HTTP tests in `RoadmapHttpTest`.
- **Acceptance criteria:**
  - [x] All `/roadmap*` GET/POST routes enforce auth, RBAC, and CSRF.
  - [x] `RoadmapHttpTest` passes (RED -> GREEN).
  - [x] `check-fast.ps1`, `migrate.php --env=dev`, and full `tests/run.php` pass.
- **Dependencies:** Task 1
- **Files likely touched:** `src/Http/RoadmapController.php`, `public/index.php`, `src/Http/LayoutView.php`, `tests/Integration/RoadmapHttpTest.php`, `CONSTRAINTS.md`
- **Estimated scope:** Medium (5 files)

## Checkpoint: Final (After Task 2)
- [x] All unit and integration tests pass
- [x] `check-fast.ps1` passes (`finding_count: 0`)
- [x] `CONSTRAINTS.md` updated, committed & pushed to `origin/main`, and Jira `RQAT-8` synced to `Done`
