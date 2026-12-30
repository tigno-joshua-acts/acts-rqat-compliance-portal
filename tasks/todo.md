# Task List: `epic-12-modern-dashboard-excel-workflow` (`RQAT-58`)

## Task 1: Quantifiable Per-Area `%` Rollup Engine (`ComplianceRollupService`) (Story 12.1)
- **Description:** Implement `App\Domain\ComplianceRollupService` computing item-weighted `Overall %` and per-area `%` (`Statutory Blockers`, `Part I General` with Lead-Sibling inheritance, `Part II Program`, `Supplemental Checks`, `CAPA Remediation`) plus `listPortfolioRollups()` across all GP/GR applications.
- **Acceptance criteria:**
  - [x] Exact `%` math verified for `0%`, partial `%`, `100%`, and Lead-Sibling Part I inheritance.
  - [x] `ComplianceRollupTest` passes (RED -> GREEN).
- **Verification:**
  - [x] Run `php c:\2026RQAT\portal\tests\run.php`
- **Dependencies:** None
- **Files likely touched:** `src/Domain/ComplianceRollupService.php`, `tests/Integration/ComplianceRollupTest.php`
- **Estimated scope:** Small (2 files)

## Task 2: Local Bootstrap 5 Sidebar Shell & De-Duplicated GP/GR Dashboard (`/`) (Story 12.2)
- **Description:** Add local `public/assets/bootstrap.min.css`, update `public/assets/app.css` with ACTS `#004684`/`#0088ce` sidebar, KPI tiles, and progress bar styles, update `LayoutView.php` to the Sidebar + Slim Topbar shell, and upgrade `GovernanceController::showOverview()` to the de-duplicated Multi-Program GP/GR Progress Dashboard.
- **Acceptance criteria:**
  - [x] Sidebar + Slim Topbar renders cleanly under strict CSP (`default-src 'self'`).
  - [x] `/` shows KPI summary + all active GP/GR programs with progress bars & per-area `%` pills and zero redundant cards/step-lists.
- **Verification:**
  - [x] Run `powershell -NoProfile -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
- **Dependencies:** Task 1
- **Files likely touched:** `public/assets/bootstrap.min.css`, `public/assets/app.css`, `src/Http/LayoutView.php`, `src/Http/GovernanceController.php`, `public/index.php`
- **Estimated scope:** Medium (5 files)

## Task 3: Excel-Style `/instrument` Grid, `.xlsx`/`.pdf` Exports & `/my-tasks` Queue (Stories 12.3–12.4)
- **Description:** Upgrade `InstrumentController` + `public/assets/app.js` with sticky-header Excel grid, instant filter/search, inline & batch `Save All Changes` (`POST /instrument/rows`), `InstrumentXlsxExporter` (3-sheet `.xlsx` + Office COM `.pdf` via `/instrument/export-xlsx` & `/instrument/export-pdf`), and `MyTasksController` (`/my-tasks` unified tracking & review queue) + `ExcelGridAndMyTasksTest`.
- **Acceptance criteria:**
  - [x] `/instrument` filters by Part/PIC/status, saves inline updates, and exports valid 3-sheet `.xlsx` and `.pdf`.
  - [x] `/my-tasks` displays assigned PIC deliverables and pending committee reviews.
  - [x] `ExcelGridAndMyTasksTest` + full `tests/run.php` and `check-fast.ps1` (`finding_count: 0`) pass.
- **Verification:**
  - [x] Run `powershell -NoProfile -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
  - [x] Run `php c:\2026RQAT\portal\tests\run.php`
- **Dependencies:** Task 2
- **Files likely touched:** `src/Domain/InstrumentXlsxExporter.php`, `src/Http/InstrumentController.php`, `src/Http/MyTasksController.php`, `public/assets/app.js`, `public/index.php`, `tests/Integration/ExcelGridAndMyTasksTest.php`, `CONSTRAINTS.md`
- **Estimated scope:** Large (7 files)

## Checkpoint: Final (After Task 3)
- [x] All unit and integration tests pass
- [x] `check-fast.ps1` passes (`finding_count: 0`)
- [x] `CONSTRAINTS.md` updated, committed & pushed to `origin/main`, and Jira `RQAT-58` (`RQAT-59`–`RQAT-62`) + Sprint 4 synced to `Done`
