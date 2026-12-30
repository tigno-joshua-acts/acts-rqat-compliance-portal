# Implementation Plan: `epic-6-committee-workflow` (`RQAT-6`)

- **Spec:** [SPEC-epic-6-committee-workflow.md](file:///c:/2026RQAT/portal/spec/SPEC-epic-6-committee-workflow.md)
- **Jira:** `RQAT-6` (Stories 6.1–6.4)

## Architecture & Components

1. **Database Schema (`sql/migrations/006_epic6_committee_workflow.sql`):**
   - `workflow_items` (`application_id` FK `BIGINT UNSIGNED`, `artifact_id` FK nullable, `title`, `origin_unit`, `lead_pic_officer_id` FK, `joint_pic_officer_ids_json`, `current_gate` `1..5`, `gate_status`, `working_drive_url`).
   - `workflow_gate_logs` (`workflow_item_id` FK, `gate_no`, `action` `ADVANCE|CHANGES_REQUESTED|GATE_HOLD|CLEARED`, `actor_officer_id` FK, `remarks`, `created_at`).
   - `committee_meetings` (`application_id` FK, `meeting_date`, `agenda`, `attendance_json`, `gate_hold_active`, `hold_reason`, `chair_officer_id` FK).
   - `gate_clearances` (`application_id` FK UNIQUE, `cleared_by_officer_id` FK, `counter_signed_by_officer_id` FK nullable, `summary_json`, `cleared_at`).
   - `bot_ratification_items` (`application_id` FK, `category` `CURRICULUM|TOSF|IPR|FDP|CAPEX|LAC`, `item_title`, `omnibus_resolution_no`, `status` `PENDING|RATIFIED`, `ratified_at`).
   - `compliance_expiry_items` (`application_id` FK nullable, `item_type`, `reference_no`, `notarized`, `expiry_date`, `notes`).

2. **Domain Services (`src/Domain/`):**
   - `CommitteeWorkflowService`: 5-gate state machine, Joint-PIC single draft, `Changes Requested` loop-back, 4-rule dual-hat anti-self-review cross-router (`GATE_ROUTING_CONFLICT` guard), cross-module Gate 4 readiness aggregator, committee meetings/holds, and 1-Page Gate Clearance generator.
   - `GovernanceExpiryService`: Omnibus BOT batching & ratification, notarization tracking, and `90/60/30`-day + `EXPIRED` alert computation.

3. **HTTP Layer (`src/Http/WorkflowController.php`, `public/index.php`, `src/Http/LayoutView.php`):**
   - Server-rendered CSP-safe views under `/workflow` with RBAC, CSRF, and TOTP step-up on Gate 4 clearance/hold.

## Implementation Order & Checkpoints

1. **Task 1 (Stories 6.1–6.3):** Migration `006_epic6_committee_workflow.sql` + `CommitteeWorkflowService` + `CommitteeWorkflowTest`.
2. **Task 2 (Story 6.4):** `GovernanceExpiryService` + `BotExpiryWatchTest`.
3. **Checkpoint 1:** Run `check-fast.ps1` + `tests/run.php`.
4. **Task 3 (HTTP + E2E):** `WorkflowController`, `/workflow*` routes in `public/index.php`, nav link in `LayoutView.php`, and `WorkflowHttpTest`.
5. **Checkpoint 2 (Final):** Run `check-fast.ps1`, `migrate.php --env=dev`, `tests/run.php`, update `CONSTRAINTS.md`, commit + push to `origin/main`, and sync Jira `RQAT-6` & child stories to `Done`.
