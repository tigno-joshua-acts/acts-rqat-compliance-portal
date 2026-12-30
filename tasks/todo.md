# Task List: `epic-11-guided-ux` (`RQAT-49`)

## Task 1: Case-Management Step Bar, Plain-English Nav & 6-Step Overview (`/`)
- **Description:** Add `LayoutView::screenGuide()` and `LayoutView::caseStepBar()`, update top navigation to plain-English labels, add CSS styles in `public/assets/app.css`, and upgrade `GovernanceController::showOverview()` to a 6-step Case Journey with live DB status.
- **Acceptance criteria:**
  - [x] `LayoutView` renders plain-English nav labels, `caseStepBar()`, and `screenGuide()`.
  - [x] `/` Overview renders the 6-step Compliance Journey with live completion status and direct action links.
  - [x] `GuidedUxTest` (Slice 1) passes (RED -> GREEN).
- **Verification:**
  - [x] Run `powershell -NoProfile -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
  - [x] Run `php c:\2026RQAT\portal\tests\run.php`
- **Dependencies:** None
- **Files likely touched:** `src/Http/LayoutView.php`, `public/assets/app.css`, `src/Http/GovernanceController.php`, `tests/Integration/GuidedUxTest.php`
- **Estimated scope:** Medium (4 files)

## Task 2: Screen Guides, Plain-English Forms, Placeholders & Empty States Across Controllers
- **Description:** Add `screenGuide()` + `caseStepBar()` banners, plain-English `<option>` labels, concrete `<input placeholder="...">` examples, and actionable empty-state prompts across `InstrumentController`, `CurriculumController`, `CalculatorController`, `VaultController`, `WorkflowController`, `CapaController`, `RoadmapController`, and `RosterAdminController`.
- **Acceptance criteria:**
  - [x] Every workspace screen displays a `Screen Guide` and `Next Step ->` link.
  - [x] Technical dropdowns (`HELD_IN_ABEYANCE`, `COMPLIED`, `NOT_COMPLIED`, etc.) and inputs have plain-English labels/examples while keeping exact backend enum values.
  - [x] `GuidedUxTest` + all 34+ tests pass in `tests/run.php` and `check-fast.ps1` passes (`finding_count: 0`).
- **Verification:**
  - [x] Run `powershell -NoProfile -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
  - [x] Run `php c:\2026RQAT\portal\tests\run.php`
- **Dependencies:** Task 1
- **Files likely touched:** `src/Http/InstrumentController.php`, `src/Http/CurriculumController.php`, `src/Http/CalculatorController.php`, `src/Http/VaultController.php`, `src/Http/WorkflowController.php`, `src/Http/CapaController.php`, `src/Http/RoadmapController.php`, `src/Http/RosterAdminController.php`, `tests/Integration/GuidedUxTest.php`, `CONSTRAINTS.md`
- **Estimated scope:** Large (10 files, uniform `screenGuide` + label updates)

## Checkpoint: Final (After Task 2)
- [x] All unit and integration tests pass
- [x] `check-fast.ps1` passes (`finding_count: 0`)
- [x] `CONSTRAINTS.md` updated, committed & pushed to `origin/main`, and Jira `RQAT-49` (`RQAT-54`–`RQAT-57`) + Sprint 3 synced to `Done`
