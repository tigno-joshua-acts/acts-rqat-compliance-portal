# Implementation Plan: `epic-8-gr-roadmap` (`RQAT-8`)

- **Spec:** [SPEC-epic-8-gr-roadmap.md](file:///c:/2026RQAT/portal/spec/SPEC-epic-8-gr-roadmap.md)
- **Jira:** `RQAT-8` (Stories 8.1–8.4)

## Architecture & Components

1. **Database Schema (`sql/migrations/007_epic8_gr_roadmap.sql`):**
   - `pre_issuance_conversions` (`application_id` FK `BIGINT UNSIGNED`, `full_name`, `role_label`, `commitment_ref`, `notarized_contract_ref`, `resignation_clearance_ref`, `file_201_ref`, `payroll_plantilla_ref`, `status` `PENDING|CONVERTED`).
   - `annual_rollout_milestones` (`application_id` FK, `academic_year`, `year_level`, `equipment_serial_verified`, `equipment_serial_numbers`, `library_titles_added`, `faculty_masters_milestone_met`, `student_accident_insurance_active`, `renewal_window_date`, `status` `PENDING|COMPLIED`).
   - `gr_conversion_checklists` (`application_id` FK UNIQUE, `capstone_outputs_verified`, `defense_panel_records_verified`, `notarized_ojt_moas_verified`, `audited_fs_3yr_verified`, `stakeholder_fee_consultation_verified`).
   - `cqi_loop_records` (`application_id` FK, `academic_year`, `po_code`, `target_pct`, `attained_pct`, `action_taken`, `remeasurement_pct`, `committee_minutes_ref`, `research_budget_pct`, `graduate_employment_rate_pct`, `employer_satisfaction_score`).

2. **Domain Service (`src/Domain/GrRoadmapService.php`):**
   - `pre_issuance_conversions` CRUD & `evaluatePreIssuanceGate()`
   - `annual_rollout_milestones` CRUD & `evaluateAnnualRollout()`
   - `gr_conversion_checklists` CRUD & `evaluateGrConversionReadiness()` (enforcing `5,000` titles, `100%` Master's faculty, physical GPU/specialized labs, Capstone/OJT/AFS checks)
   - `cqi_loop_records` CRUD & `evaluateCqiLoop()` (`2-5%` research budget + closing-the-loop actions)

3. **HTTP Layer (`src/Http/RoadmapController.php`, `public/index.php`, `src/Http/LayoutView.php`):**
   - Server-rendered CSP-safe views under `/roadmap` with RBAC + CSRF enforcement on all mutations.

## Implementation Order & Checkpoints

1. **Task 1 (Stories 8.1–8.4):** Migration `007_epic8_gr_roadmap.sql` + `GrRoadmapService` + `GrRoadmapTest`.
2. **Task 2 (HTTP + E2E):** `RoadmapController`, `/roadmap*` routes in `public/index.php`, nav link in `LayoutView.php`, and `RoadmapHttpTest`.
3. **Checkpoint (Final):** Run `check-fast.ps1`, `migrate.php --env=dev`, `tests/run.php`, update `CONSTRAINTS.md`, commit + push to `origin/main`, and sync Jira `RQAT-8` & child stories to `Done`.
