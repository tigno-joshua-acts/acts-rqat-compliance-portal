# Implementation Plan: `epic-3-curriculum-obe` (`RQAT-3`)

- **Spec:** [SPEC-epic-3-curriculum-obe.md](file:///c:/2026RQAT/portal/spec/SPEC-epic-3-curriculum-obe.md)
- **Jira:** `RQAT-3` (`RQAT-17`, `RQAT-18`, `RQAT-19`, `RQAT-20`)

## Architecture & Components

1. **Database Schema (`sql/migrations/004_epic3_curriculum_obe.sql`):**
   - `curriculum_courses` (`application_id` FK `BIGINT UNSIGNED`, `year_level`, `semester`, `course_code`, `course_title`, `course_cluster`, `lec_units`, `lab_units`, `total_units`, `scheduled_contact_hours_wk`, `nstp_component`, `emc_track`, `prereq_codes`, `coreq_codes`, `is_institutional`, `created_by_officer_id`).
   - `campus_rooms` (`room_code` UNIQUE, `room_type`, `capacity`).
   - `room_schedules` (`application_id` FK, `course_id` FK, `room_id` FK, `section_code`, `cohort_type`, `day_of_week`, `start_time`, `end_time`, `signed_by`).
   - `curriculum_po_maps` (`application_id` FK, `course_id` FK, `po_code`, `level` `I|P|D`).
   - `obtl_syllabi` (`application_id` FK, `course_id` FK UNIQUE, `po_mapped`, `performance_indicators_aligned`, `rubrics_attached`, `prepared_by_name`, `prepared_by_signed`, `content_matches_title`, `drive_url`, `regional_rollout_override_note`).
   - `obe_isa_deliverables` (`application_id` FK, `deliverable_code`, `status`, `drive_url`, `content_fingerprint`, `cqi_calendar_present`, `linked_assessment_deliverable_id`).
   - `ipr_manual_records` (`application_id` FK UNIQUE, `bot_resolution_no`, `president_signed`, `toc_clean`, `disclosure_forms_attached`, `open_source_cc_rules_present`, `drive_url`).

2. **Domain Services (`src/Domain/`):**
   - `CurriculumService`: prospectus CRUD, institutional course separation, GE/PATHFIT/NSTP/Peace-IP/PSG unit & track checks, OJT threshold check (`70%`/`80%`), and prerequisite/corequisite chain validation.
   - `UtilizationService`: `1:1`/`1:3` contact-hour math, `PATHFIT` encoding guard, room/section schedule conflict & capacity checks, weekly utilization %, and CSV export.
   - `ObeIprService`: Course-to-PO `I/P/D` mapping, 4-year OBTLP completeness & mismatch checks, 6-deliverable OBE/ISA auto-initialization + anti-shared-draft check, and BOT-approved IPR Manual verification.

3. **HTTP Layer (`src/Http/CurriculumController.php`, `public/index.php`, `src/Http/LayoutView.php`):**
   - Server-rendered CSP-safe views under `/curriculum` with RBAC + CSRF enforcement on all mutations.

## Implementation Order & Checkpoints

1. **Task 1 (`RQAT-17`):** Migration `004_epic3_curriculum_obe.sql` + `CurriculumService` + `CurriculumValidationTest`.
2. **Task 2 (`RQAT-18`):** `UtilizationService` + `ContactHourUtilizationTest`.
3. **Checkpoint 1:** Run `check-fast.ps1` + `tests/run.php`.
4. **Task 3 (`RQAT-19` & `RQAT-20`):** `ObeIprService` + `ObtlObeIprTest`.
5. **Task 4 (HTTP + E2E):** `CurriculumController`, routes in `public/index.php`, nav link in `LayoutView.php`, and `CurriculumHttpTest`.
6. **Checkpoint 2 (Final):** Run `check-fast.ps1`, `migrate.php --env=dev`, `tests/run.php`, update `CONSTRAINTS.md` baseline, and sync Jira `RQAT-3` (`RQAT-17`–`RQAT-20`).

## Risks & Mitigations

- **FK Type Mismatch:** Always match `BIGINT UNSIGNED` to `applications(application_id)` and `officers(officer_id)`.
- **Hygiene Leaks:** Never use forbidden literal strings in PHP/SQL/test files; verify with `check-fast.ps1` after each slice.
- **Scope Creep:** Keep syllabus OCR/parsing and Epic 4 faculty/library/lab ratios out of Epic 3.
