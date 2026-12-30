# Spec: `epic-8-gr-roadmap` (ACTS RQAT Compliance Portal — V1)

- **Module ID:** `epic-8-gr-roadmap` ([capability-map.md](file:///c:/2026RQAT/portal/spec/capability-map.md))
- **Jira Epic:** `RQAT-8` (Stories 8.1–8.4)
- **Depends On:** `epic-1-governance-auth`, `epic-2-ched-instrument`, `epic-3-curriculum-obe`, `epic-4-quantitative-calculators`, `epic-6-committee-workflow`
- **Governing Basis:** `MORPHE (CMO No. 40, s. 2008)`, `CMO No. 46, s. 2012 (IQAA)`, `CMO No. 22, s. 2021`, `CMO No. 104, s. 2017`, and CHED longitudinal GP -> Pre-Issuance -> Renewal -> GR progression rules.

---

## Assumptions

ASSUMPTIONS I'M MAKING:
1. **Reuse Epic 1–6 Spine:** All endpoints and server-rendered pages reuse `App\Config\Database`, `App\Security\HttpGuard`, `App\Http\LayoutView` (`CSP: default-src 'self'`), `App\Domain\LibraryLabCalculatorService`, and `App\Domain\LeadershipFacultyService`.
2. **GR Strictness Override Evaluation:** `evaluateGrConversionReadiness()` evaluates existing `library_assessments`, `lab_assessments`, and `faculty_members` strictly under `GR` rules (`>= 5,000` titles, physically commissioned GPU/specialized labs, `100%` Master's-qualified faculty, zero GP PO-only allowances) without mutating the application's stored `stage` until the user explicitly promotes it.
3. **In-Portal Renewal Alerts:** Annual permit renewal window alerts are displayed in `/roadmap` (zero outbound email).
-> Correct me now or I'll proceed with these.

---

## Objective

Build the **Longitudinal GP -> Pre-Issuance -> Renewal -> GR Roadmap** inside `/roadmap` so HR Officers, Deans, Program Chairs, Accreditation Focal Persons, and the VPAA can:
1. Convert every GP `Letter of Commitment` into an executed Notarized FT Contract + prior-employer resignation/clearance + 201/plantilla link before `PRE_ISSUANCE` completes (Story 8.1).
2. Track annual GP renewal milestones, physical serial-numbered equipment delivery replacing GP Undertakings, library additions, Master's milestones, and student accident insurance across Years 1–4 (Story 8.2).
3. Enforce a **GR Conversion Readiness Gate** switching validators to full `GR` thresholds (`5,000` titles, `100%` Master's faculty, physical specialized labs, notarized OJT MOAs, Capstone/defense records, and 3-yr Audited Financial Statements) (Story 8.3).
4. Record annual CQI Closing-the-Loop cycles (PO attainment vs. targets, actions taken, re-measurement), `2-5%` research budget utilization, and graduate/employer tracer metrics (Story 8.4).

---

## Scope & Functional Requirements

### 1. Pre-Issuance Commitment-to-Contract & Resignation Gate (Story 8.1)
- **Conversions Table (`pre_issuance_conversions`):**
  - Tracks `application_id`, `full_name`, `role_label`, `commitment_ref`, `notarized_contract_ref`, `resignation_clearance_ref`, `file_201_ref`, `payroll_plantilla_ref`, `status` (`PENDING` | `CONVERTED`).
  - `evaluatePreIssuanceGate(int $applicationId)` blocks `PRE_ISSUANCE` completion unless all recorded commitment hires are `CONVERTED` with non-empty `notarized_contract_ref`, `resignation_clearance_ref`, `file_201_ref`, and `payroll_plantilla_ref`.

### 2. Annual Permit Renewal & Year-Level Rollout Monitor (Story 8.2)
- **Rollout Milestones (`annual_rollout_milestones`):**
  - Tracks `application_id`, `academic_year`, `year_level` (`1`..`4`), `equipment_serial_verified`, `equipment_serial_numbers`, `library_titles_added`, `faculty_masters_milestone_met`, `student_accident_insurance_active`, `renewal_window_date`, `status` (`PENDING` | `COMPLIED`).
  - Flags any milestone where `equipment_serial_verified = 0` or `student_accident_insurance_active = 0` or `faculty_masters_milestone_met = 0`.

### 3. Year 3/4 Government Recognition (GR) Conversion Readiness Gate (Story 8.3)
- **GR Checklist (`gr_conversion_checklists`):**
  - Tracks per `application_id`: `capstone_outputs_verified`, `defense_panel_records_verified`, `notarized_ojt_moas_verified`, `audited_fs_3yr_verified`, `stakeholder_fee_consultation_verified`.
- **GR Readiness Evaluator (`evaluateGrConversionReadiness`):**
  - Enforces `titles_count >= 5000` (from `library_assessments`).
  - Enforces `gpu_physically_commissioned = 1` for `BSEMC` (no GP PO-only allowance).
  - Enforces `100%` of assigned `CORE_PROF`/`GE` faculty hold `MASTERS`, `MSCS`, or `DOCTORATE` (no `BS`-only teaching exceptions at GR).
  - Enforces all 5 flags in `gr_conversion_checklists`.

### 4. CQI Closing-the-Loop & Graduate Tracer Tracker (Story 8.4)
- **CQI & Tracer Records (`cqi_loop_records`):**
  - Tracks `application_id`, `academic_year`, `po_code`, `target_pct`, `attained_pct`, `action_taken`, `remeasurement_pct`, `committee_minutes_ref`, `research_budget_pct`, `graduate_employment_rate_pct`, `employer_satisfaction_score`.
  - Validates `research_budget_pct >= 2.0` (`2-5%` institutional research budget floor) and presence of `action_taken` + `committee_minutes_ref` whenever `attained_pct < target_pct`.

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
├── sql/migrations/007_epic8_gr_roadmap.sql
├── src/Domain/
│   └── GrRoadmapService.php
├── src/Http/
│   └── RoadmapController.php
└── tests/Integration/
    ├── GrRoadmapTest.php
    └── RoadmapHttpTest.php
```

---

## Code Style & Testing Strategy

- Strict types (`declare(strict_types=1);`), prepared statements only, zero `@` suppression, zero external dependencies, strict CSP (`default-src 'self'`), zero forbidden terminology.
- Tests cover:
  - `GrRoadmapTest`: Pre-Issuance commitment-to-contract gate, annual rollout equipment serial & insurance checks, GR conversion readiness (`5,000` titles, `100%` Master's faculty, physical GPU lab, 3-yr AFS, Capstone/OJT MOAs), and CQI closing-the-loop + `2-5%` research budget check.
  - `RoadmapHttpTest`: authenticated `/roadmap*` GET/POST routes, RBAC, and CSRF enforcement.

---

## Boundaries

- **Always do:** Run `check-fast.ps1` and `tests/run.php` after every slice; enforce RBAC + CSRF on all POST routes; keep `finding_count: 0`.
- **Ask first:** Modifying Epic 1–6 tables or adding external dependencies.
- **Never do:** Suppress errors with `@`, use `mail()`, bypass CSRF/RBAC, or leak forbidden terminology.

---

## Success Criteria

1. Migration `007_epic8_gr_roadmap.sql` applies cleanly on `dev` and `test`.
2. Pre-Issuance conversion gate blocks until 100% of GP commitment hires have Notarized Contract, Resignation/Clearance, 201 file, and payroll/plantilla refs.
3. Annual rollout tracker verifies physical equipment serials, library additions, Master's milestones, and student insurance.
4. GR Conversion Readiness Gate enforces `5,000` titles, `100%` Master's faculty, physical specialized labs, Capstone/defense records, notarized OJT MOAs, and 3-yr AFS.
5. CQI & tracer tracker validates PO attainment, closing-the-loop actions, `2-5%` research budget, and graduate/employer metrics.
6. `check-fast.ps1` (`finding_count: 0`) and all `tests/run.php` tests pass.

---

## Out of Scope (Deferred)

- Post-RQAT CAPA & Resubmission (`epic-7-capa-resubmission`, covered in the final module).

---

## Open Questions

None — all requirements trace directly to `Epic 8`.
