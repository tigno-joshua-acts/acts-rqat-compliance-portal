# Task List: `epic-6-committee-workflow` (`RQAT-6`)

## Task 1: Schema + 5-Gate State Machine, Dual-Hat Router & Gate 4 Clearance (Stories 6.1–6.3)
- **Description:** Add `006_epic6_committee_workflow.sql` and `CommitteeWorkflowService` for 5-gate progression, single-file Joint-PIC consolidation, `Changes Requested` loop-backs, all 4 dual-hat anti-self-review rules (`GATE_ROUTING_CONFLICT`), cross-module Gate 4 lock, committee meetings/holds, and 1-Page Gate Clearance.
- **Acceptance criteria:**
  - [x] `006_epic6_committee_workflow.sql` applies cleanly on `test` and `dev`.
  - [x] Self-approval or dual-hat conflict throws `GATE_ROUTING_CONFLICT`.
  - [x] Gate 4 locks when any blocker/deficiency is open and clears when resolved.
  - [x] `CommitteeWorkflowTest` passes (RED -> GREEN).
- **Dependencies:** None
- **Files likely touched:** `sql/migrations/006_epic6_committee_workflow.sql`, `src/Domain/CommitteeWorkflowService.php`, `tests/Integration/CommitteeWorkflowTest.php`
- **Estimated scope:** Medium (3 files)

## Task 2: Omnibus BOT Batching, Notarization & 90/60/30-Day Expiry Watch (Story 6.4)
- **Description:** Implement `GovernanceExpiryService` to batch pending BOT items into Omnibus Resolutions, track notarization, and compute `EXPIRED`, `CRITICAL_30D`, `WARNING_60D`, `NOTICE_90D`, and `OK` alert tiers.
- **Acceptance criteria:**
  - [x] Omnibus BOT batching ratifies grouped items under one resolution number.
  - [x] `90/60/30`-day and `EXPIRED` tiers compute accurately.
  - [x] `BotExpiryWatchTest` passes (RED -> GREEN).
- **Dependencies:** Task 1
- **Files likely touched:** `src/Domain/GovernanceExpiryService.php`, `tests/Integration/BotExpiryWatchTest.php`
- **Estimated scope:** Small (2 files)

## Checkpoint: After Tasks 1-2
- [x] `check-fast.ps1` passes (`finding_count: 0`)
- [x] `tests/run.php` passes with zero regressions

## Task 3: `/workflow` HTTP Controller, Routes, Nav Link & E2E Tests
- **Description:** Wire `WorkflowController`, `/workflow*` routes in `public/index.php`, primary nav link in `LayoutView.php`, and end-to-end HTTP tests in `WorkflowHttpTest`.
- **Acceptance criteria:**
  - [x] All `/workflow*` GET/POST routes enforce auth, RBAC, CSRF, and TOTP step-up on Gate 4 clearance.
  - [x] `WorkflowHttpTest` passes (RED -> GREEN).
  - [x] `check-fast.ps1`, `migrate.php --env=dev`, and full `tests/run.php` pass.
- **Dependencies:** Tasks 1-2
- **Files likely touched:** `src/Http/WorkflowController.php`, `public/index.php`, `src/Http/LayoutView.php`, `tests/Integration/WorkflowHttpTest.php`, `CONSTRAINTS.md`
- **Estimated scope:** Medium (5 files)

## Checkpoint: Final (After Task 3)
- [x] All unit and integration tests pass
- [x] `check-fast.ps1` passes (`finding_count: 0`)
- [x] `CONSTRAINTS.md` updated, committed & pushed to `origin/main`, and Jira `RQAT-6` synced to `Done`
