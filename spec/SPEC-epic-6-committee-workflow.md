# Spec: `epic-6-committee-workflow` (ACTS RQAT Compliance Portal — V1)

- **Module ID:** `epic-6-committee-workflow` ([capability-map.md](file:///c:/2026RQAT/portal/spec/capability-map.md))
- **Jira Epic:** `RQAT-6` (Stories 6.1–6.4)
- **Depends On:** `epic-1-governance-auth` (`RQAT-1`), `epic-2-ched-instrument` (`RQAT-2`), `epic-3-curriculum-obe` (`RQAT-3`), `epic-4-quantitative-calculators` (`RQAT-4`), `epic-5-artifact-vault-hygiene` (`RQAT-5`)
- **Governing Basis:** `MORPHE (CMO No. 40, s. 2008)`, `CMO No. 46, s. 2012 (IQAA)`, and the 5-Gate Committee Review Lifecycle & 4 Dual-Hat Anti-Self-Review Rules.

---

## Assumptions

ASSUMPTIONS I'M MAKING:
1. **Reuse Epic 1–5 Spine:** All endpoints and server-rendered pages reuse `App\Config\Database`, `App\Security\HttpGuard` (CSRF, 8-role RBAC, TOTP step-up for Gate 4/5 clearances & holds), `App\Http\LayoutView`, `App\Domain\InstrumentEngineService`, `App\Domain\ArtifactVaultService`, `App\Domain\CurriculumService`, `App\Domain\ObeIprService`, `App\Domain\LeadershipFacultyService`, `App\Domain\LoadInventoryService`, and `App\Domain\LibraryLabCalculatorService`.
2. **Database-Driven Cross-Router:** Dual-hat officer assignments and unit/committee roles come from `officers` and `officer_roles` (seeded in Epic 1), while explicit cross-routing rules (`VPAA -> VP_SAS`, `Tigno <-> Buenaventura`, `Yamson <-> Valera`, `Amergo -> non-self Line-VP/Dean`, `Caindoy -> non-self Line-VP/Dean`, `MIS -> Secretariat`) are resolved deterministically by `CommitteeWorkflowService` and logged in `workflow_gate_logs`.
3. **1-Page Gate Clearance Output:** The 1-Page Pre-Submission Gate Clearance Form is rendered as a clean printable HTML summary and downloadable controlled `.docx` via `ArtifactVaultService` (`ACTS-QA-FM-001`) when Gate 4 clears.
4. **In-Portal Expiry Alerts:** Per zero-email policy, 90/60/30-day expiry alerts are surfaced in the `/workflow` dashboard and persisted in `compliance_expiry_items` (no outbound email).
-> Correct me now or I'll proceed with these.

---

## Objective

Operationalize the **5-Gate CHED RQAT Compliance Committee Review Lifecycle** inside `/workflow` so that:
1. Every deliverable moves through **Gates 1–5** with single-file Joint-PIC consolidation, `Changes Requested` loop-backs to Gate 1, and immutable timestamped sign-offs (Story 6.1).
2. All **4 Dual-Hat Anti-Self-Review Rules** automatically compute the required non-self reviewer/counter-signer at every gate and hard-block any attempted self-approval with `GATE_ROUTING_CONFLICT` (Story 6.2).
3. **Gate 4 (Chairperson IQAA Gate)** automatically locks whenever any `STATUTORY_BLOCKER`, hygiene finding, or critical `CMO_DEFICIENCY` across Epics 2–5 remains unresolved, records Committee meeting agendas/attendance/Gate Hold decisions, and generates the **1-Page Pre-Submission Gate Clearance Form** (Story 6.3).
4. Pending Board of Trustees items batch into an **Omnibus BOT Resolution**, notarization status is tracked on legal instruments, and recurring permits/MOAs/PRC licenses surface **90/60/30-day expiry alerts** (Story 6.4).

---

## Scope & Functional Requirements

### 1. 5-Gate Review State Machine & Joint-PIC Co-Authoring (Story 6.1)
- **Deliverable Workflow Items (`workflow_items`, `workflow_gate_logs`):**
  - Tracks `application_id`, `artifact_id` (optional link to `artifacts`), `title`, `lead_pic_officer_id`, `joint_pic_officer_ids_json`, `origin_unit` (`IICT` | `IMPS` | `OSAS` | `REGISTRAR` | `MIS` | `VPAA` | `FINANCE` | `LIBRARY`), `current_gate` (`1`..`5`), `gate_status` (`IN_PROGRESS` | `CHANGES_REQUESTED` | `GATE_HOLD` | `CLEARED`), `working_drive_url` (single active working draft across Lead + Joint PICs).
  - Supports advancing `Gate 1 -> 2 -> 3 -> 4 -> 5` with actor role & anti-self-review validation, and `Changes Requested` loop-back from Gate 2/3/4 back to Gate 1 with mandatory `remarks`.
  - Records every transition, sign-off, loop-back, and hold in `workflow_gate_logs`.

### 2. Dynamic 4-Rule Dual-Hat Anti-Self-Review Cross-Router (Story 6.2)
- **Deterministic Reviewer Resolution (`resolveGateReviewers`):**
  - **Rule 1 (VPAA Supervision):** Any deliverable originated or supervised by `VPAA` requires `VP_SAS` as mandatory Gate 4 counter-signer (VPAA cannot solo-clear at Gate 4).
  - **Rule 2 (Secretariat Swap):** At Gate 2, if the author/originator belongs to `IICT` Secretariat (`Tigno`), Gate 2 QC routes to `IMPS` Secretariat (`Buenaventura`), and vice versa.
  - **Rule 3 (Co-Chair Dean Swap & MIS Gate 5):** At Gate 3, if the author/originator belongs to `IICT` (`Yamson`), Gate 3 routes to `IMPS` Co-Chair Dean (`Valera`), and vice versa; MIS-owned files route to Secretariat verification at Gate 5.
  - **Rule 4 (Unit-Head Dual-Hat):** Items from `OSAS` (`Amergo`) vs. `BSOA`, or `REGISTRAR` (`Caindoy`) vs. `NSTP`, route to a non-self Line-VP/Dean at Gate 3.
- **Hard Self-Review Block:** Attempting to approve/clear a gate where `actor_officer_id == lead_pic_officer_id`, `actor_officer_id` is in `joint_pic_officer_ids`, or `actor_officer_id` violates Rules 1–4 throws/returns `GATE_ROUTING_CONFLICT` (`409` HTTP / domain exception).

### 3. 1-Page Pre-Submission Gate Clearance & Chairperson Gate Hold (Story 6.3)
- **Cross-Module Gate 4 Aggregator (`evaluateGate4Readiness`):**
  - Aggregates readiness from:
    - Epic 2 (`InstrumentEngineService::evaluateApplicationInstrumentReadiness`): zero open `STATUTORY_BLOCKER` (`SB-01`..`SB-07`) and zero `NOT_COMPLIED` statutory rows.
    - Epic 5 (`ArtifactVaultService` / `HygieneScannerService`): zero `HYGIENE_BLOCKED` active revisions.
    - Epic 3 (`CurriculumService`, `UtilizationService`, `ObeIprService`): curriculum, contact-hour, 4-yr OBTLP, OBE/ISA, and IPR checks.
    - Epic 4 (`LeadershipFacultyService`, `LoadInventoryService`, `LibraryLabCalculatorService`): leadership recency/pre-issuance gate, faculty quorum/shares, load/PCs, library, and lab checks.
  - Locks Gate 4 (`gate4_locked = true`) if any `STATUTORY_BLOCKER`, hygiene block, or critical `CMO_DEFICIENCY` remains open.
- **Committee Meetings & Gate Hold (`committee_meetings`):**
  - Tracks meeting date, agenda, attendance list, `gate_hold_active`, and hold reason.
- **1-Page Gate Clearance (`gate_clearances`):**
  - Generates a structured 1-Page Pre-Submission Gate Clearance summary per `application_id` (requires TOTP step-up to sign/issue).

### 4. BOT Ratification Batching, Notarization & 90/60/30-Day Expiry Watch (Story 6.4)
- **Omnibus BOT Batching (`bot_ratification_items`):**
  - Batches pending items (`CURRICULUM`, `TOSF`, `IPR`, `FDP`, `CAPEX`, `LAC`) per `application_id` into a single Omnibus Resolution / Secretary's Certificate summary (`omnibus_resolution_no`, `ratified_at`).
- **Notarization & 90/60/30-Day Expiry Watch (`compliance_expiry_items`):**
  - Tracks recurring permits/MOAs/licenses (`FSIC`, `SANITARY`, `SECURITY_MOA`, `DENTAL_MOA`, `HOSPITAL_MOA`, `PRC_ID`, `NOTARIZED_CONTRACT`), `notarized` flag, and `expiry_date`.
  - Computes alert tier against reference date: `EXPIRED` (`<= 0d`), `CRITICAL_30D` (`<= 30d`), `WARNING_60D` (`<= 60d`), `NOTICE_90D` (`<= 90d`), or `OK` (`> 90d`).

---

## Tech Stack & Commands

- **Backend:** Native PHP `8.2.12` (`declare(strict_types=1);`, PDO `mysql`, `ATTR_EMULATE_PREPARES => false`).
- **Database:** MySQL 8.0 / MariaDB 10.4+ (`actscolleges_rqat_{dev,test,tst,prod}`, `utf8mb4_unicode_ci`).
- **Commands:**
  - Migrate Dev: `php c:\2026RQAT\portal\scripts\migrate.php --env=dev`
  - Fast Check: `powershell -NoProfile -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
  - Full Test Suite: `php c:\2026RQAT\portal\tests\run.php`

---

## Project Structure (Additions)

```
portal/
├── sql/migrations/006_epic6_committee_workflow.sql
├── src/Domain/
│   ├── CommitteeWorkflowService.php
│   └── GovernanceExpiryService.php
├── src/Http/
│   └── WorkflowController.php
└── tests/Integration/
    ├── CommitteeWorkflowTest.php
    ├── BotExpiryWatchTest.php
    └── WorkflowHttpTest.php
```

---

## Code Style & Testing Strategy

- Strict types (`declare(strict_types=1);`), prepared statements only, zero `@` suppression, zero external dependencies, strict CSP (`default-src 'self'`), zero forbidden terminology.
- Tests cover:
  - `CommitteeWorkflowTest`: 5-gate progression, single working draft for Lead + Joint PICs, `Changes Requested` loop-back, all 4 dual-hat anti-self-review rules, `GATE_ROUTING_CONFLICT` hard-block, Gate 4 lock on open blocker/deficiency, and 1-Page Gate Clearance generation.
  - `BotExpiryWatchTest`: Omnibus BOT batching, notarization tracking, and `90/60/30`-day + expired alert tiers.
  - `WorkflowHttpTest`: authenticated `/workflow*` GET/POST routes, CSRF, RBAC, and TOTP step-up on Gate 4 clearance.

---

## Boundaries

- **Always do:** Run `check-fast.ps1` and `tests/run.php` after every slice; enforce RBAC + CSRF + step-up on Gate 4/5 clearances; keep `finding_count: 0`.
- **Ask first:** Modifying Epic 1–5 tables or adding external dependencies.
- **Never do:** Suppress errors with `@`, use `mail()`, bypass CSRF/RBAC/anti-self-review, or leak forbidden terminology.

---

## Success Criteria

1. Migration `006_epic6_committee_workflow.sql` applies cleanly on `dev` and `test`.
2. 5-Gate state machine, Joint-PIC single draft, and `Changes Requested` loop-backs work with full audit logs.
3. All 4 dual-hat anti-self-review rules route deterministically and block self-approval with `GATE_ROUTING_CONFLICT`.
4. Gate 4 locks automatically on any open blocker/hygiene/critical deficiency and generates the 1-Page Gate Clearance Form when clear.
5. Omnibus BOT batching, notarization tracking, and 90/60/30-day expiry alerts work accurately.
6. `check-fast.ps1` (`finding_count: 0`) and all `tests/run.php` tests pass.

---

## Out of Scope (Deferred)

- GR 3-Year Roadmap (`epic-8-gr-roadmap`) and Post-RQAT CAPA & Resubmission (`epic-7-capa-resubmission`) — covered in the final two modules.

---

## Open Questions

None — all rules trace directly to `Epic 6` and `silent-qa-committee-lifecycle`.
