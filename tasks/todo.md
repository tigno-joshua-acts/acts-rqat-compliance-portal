# Task List: `epic-4-quantitative-calculators` (`RQAT-4`)

## Task 1: Schema + Leadership & Disaggregated Faculty Engine (`RQAT-21`, `RQAT-22`)
- **Description:** Add `005_epic4_quantitative_calculators.sql` and `LeadershipFacultyService` to enforce single Program Chair assignment, `3/5` & `10/12` recency, GP-vs.-Pre-Issuance contract/resignation gates, cross-program FT double-count blocking, `>= 3` FT quorum, `>= 40%` FT share, BSCS `60%`/`30%` shares, and GE/PE validation.
- **Acceptance criteria:**
  - [x] `005_epic4_quantitative_calculators.sql` applies cleanly on `test` and `dev`.
  - [x] Cross-program FT quorum double-counting is blocked.
  - [x] `LeadershipFacultyTest` passes (RED -> GREEN).
- **Dependencies:** None
- **Files likely touched:** `sql/migrations/005_epic4_quantitative_calculators.sql`, `src/Domain/LeadershipFacultyService.php`, `tests/Integration/LeadershipFacultyTest.php`
- **Estimated scope:** Medium (3 files)

## Task 2: Dual `24u / 30h` Load, Consultation & `1:3` PC Validator (`RQAT-23`)
- **Description:** Implement `LoadInventoryService` to enforce `<= 24u` AND `<= 30h`, `<= 4` preps, `<= 6h` overload, Dean `<= 9h`, Chair `<= 12h`, `>= 4h/wk` class-day consultation, outside-teaching permits, and `1 PC per 3 FTE + 1 per admin`.
- **Acceptance criteria:**
  - [x] `21u / 35h` load is flagged as `CMO_DEFICIENCY`.
  - [x] Weekend-only consultation and missing outside-teaching permits are flagged.
  - [x] `LoadInventoryTest` passes (RED -> GREEN).
- **Dependencies:** Task 1
- **Files likely touched:** `src/Domain/LoadInventoryService.php`, `tests/Integration/LoadInventoryTest.php`
- **Estimated scope:** Small (2 files)

## Checkpoint: After Tasks 1-2
- [x] `check-fast.ps1` passes (`finding_count: 0`)
- [x] `tests/run.php` passes with zero regressions

## Task 3: `CMO 22 s. 2021` Library & Specialized GPU/Lab Calculators (`RQAT-24`)
- **Description:** Implement `LibraryLabCalculatorService` for `3,000`/`5,000` titles, `10%` Filipiniana, `20%` currency, `5` books/course, `3` journals, `50` periodicals, `5%` vs `15%` seating, population staffing tiers, `1:5` & `1:1` lab ratios, `4 Mbps/500` vs `50 Mbps`, and BSEMC GPU GP-PO vs GR-commissioned rules.
- **Acceptance criteria:**
  - [x] Statutory failures emit `CMO_DEFICIENCY` and stretch-target gaps emit `QA_ADVISORY`.
  - [x] `LibraryLabCalculatorTest` passes (RED -> GREEN).
- **Dependencies:** Task 1
- **Files likely touched:** `src/Domain/LibraryLabCalculatorService.php`, `tests/Integration/LibraryLabCalculatorTest.php`
- **Estimated scope:** Small (2 files)

## Task 4: `/calculators` HTTP Controller, Routes, Nav Link & E2E Tests
- **Description:** Wire `CalculatorController`, `/calculators*` routes in `public/index.php`, primary nav link in `LayoutView.php`, and end-to-end HTTP tests in `CalculatorHttpTest`.
- **Acceptance criteria:**
  - [x] All `/calculators*` GET/POST routes enforce auth, RBAC, and CSRF.
  - [x] `CalculatorHttpTest` passes (RED -> GREEN).
  - [x] `check-fast.ps1`, `migrate.php --env=dev`, and full `tests/run.php` pass.
- **Dependencies:** Tasks 1-3
- **Files likely touched:** `src/Http/CalculatorController.php`, `public/index.php`, `src/Http/LayoutView.php`, `tests/Integration/CalculatorHttpTest.php`, `CONSTRAINTS.md`
- **Estimated scope:** Medium (5 files)

## Checkpoint: Final (After Task 4)
- [x] All unit and integration tests pass
- [x] `check-fast.ps1` passes (`finding_count: 0`)
- [x] `CONSTRAINTS.md` updated, committed & pushed to `origin/main`, and Jira `RQAT-4` (`RQAT-21`–`RQAT-24`) synced to `Done`
