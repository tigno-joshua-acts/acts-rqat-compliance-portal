# Implementation Plan: `epic-4-quantitative-calculators` (`RQAT-4`)

- **Spec:** [SPEC-epic-4-quantitative-calculators.md](file:///c:/2026RQAT/portal/spec/SPEC-epic-4-quantitative-calculators.md)
- **Jira:** `RQAT-4` (`RQAT-21`, `RQAT-22`, `RQAT-23`, `RQAT-24`)

## Architecture & Components

1. **Database Schema (`sql/migrations/005_epic4_quantitative_calculators.sql`):**
   - `program_leadership` (`application_id` FK `BIGINT UNSIGNED`, `role` `DEAN|PROGRAM_CHAIR`, `recency_route`, `relevant_years_in_window`, `so_cav_verified`, `prc_required`, `prc_license_no`, `non_ft_elsewhere_cleared`, `name_spelling_consistent`, `letter_of_commitment_filed`, `notarized_contract_filed`, `prior_resignation_filed`).
   - `faculty_members` (`faculty_code` UNIQUE, `full_name`, `employment_type` `FT|PT`, `degree_tier` `BS|MASTERS|MSCS|DOCTORATE`, `is_cs_degree`, `is_ge_faculty`, `is_pe_faculty`, `fixed_ft_pay`, `outside_teaching_permit_filed`, `quorum_home_application_id` FK nullable, `consultation_hrs_wk`, `consultation_days`, `admin_role` `NONE|DEAN|CHAIR`).
   - `faculty_assignments` (`application_id` FK, `faculty_id` FK, `course_code`, `term_label`, `units`, `contact_hrs_wk`, `prep_code`, `course_category` `CORE_PROF|GE|PE`).
   - `facility_pc_inventory` (`application_id` FK UNIQUE, `faculty_room_pcs`, `fte_faculty_count`, `admin_headcount`).
   - `library_assessments` (`application_id` FK UNIQUE, `student_population`, `titles_count`, `filipiniana_titles`, `last_5yr_titles`, `prof_courses_count`, `books_per_prof_course_min`, `journals_count`, `periodicals_count`, `seating_capacity`, `ft_librarians`, `ft_library_staff`, `e_db_active`, `collection_policy_5pt`, `consortia_moa_notarized`).
   - `lab_assessments` (`application_id` FK UNIQUE, `student_population`, `total_workstations`, `largest_lab_class_size`, `lab_room_workstations`, `bandwidth_mbps`, `bsemc_gpu_compliant`, `gpu_po_signed`, `gpu_delivery_scheduled`, `gpu_undertaking_notarized`, `gpu_physically_commissioned`).

2. **Domain Services (`src/Domain/`):**
   - `LeadershipFacultyService`: Dean/Chair qualification, `3/5` & `10/12` recency, GP-vs.-Pre-Issuance contract/resignation gate, cross-program FT double-count prevention, `>= 3` FT quorum, `>= 40%` FT unit share, `BSCS` `60%`/`30%` shares, and GE/PE validation.
   - `LoadInventoryService`: Dual `<= 24u` AND `<= 30h` caps, `<= 4` preps, `<= 6h` overload, Dean `<= 9h`, Chair `<= 12h`, `>= 4h/wk` class-day consultation, outside-teaching permit check, and `1:3 + admin` PC inventory.
   - `LibraryLabCalculatorService`: `CMO 22 s. 2021` collection/currency/seating/staffing tiers and IT/BSEMC GPU lab ratios with `CMO_DEFICIENCY` vs `QA_ADVISORY` split.

3. **HTTP Layer (`src/Http/CalculatorController.php`, `public/index.php`, `src/Http/LayoutView.php`):**
   - Server-rendered CSP-safe views under `/calculators` with RBAC + CSRF enforcement on all mutations.

## Implementation Order & Checkpoints

1. **Task 1 (`RQAT-21`, `RQAT-22`):** Migration `005_epic4_quantitative_calculators.sql` + `LeadershipFacultyService` + `LeadershipFacultyTest`.
2. **Task 2 (`RQAT-23`):** `LoadInventoryService` + `LoadInventoryTest`.
3. **Checkpoint 1:** Run `check-fast.ps1` + `tests/run.php`.
4. **Task 3 (`RQAT-24`):** `LibraryLabCalculatorService` + `LibraryLabCalculatorTest`.
5. **Task 4 (HTTP + E2E):** `CalculatorController`, `/calculators*` routes in `public/index.php`, nav link in `LayoutView.php`, and `CalculatorHttpTest`.
6. **Checkpoint 2 (Final):** Run `check-fast.ps1`, `migrate.php --env=dev`, `tests/run.php`, update `CONSTRAINTS.md`, commit + push to `origin/main`, and sync Jira `RQAT-4` (`RQAT-21`–`RQAT-24`).

## Risks & Mitigations

- **FK Type Mismatch:** Match `BIGINT UNSIGNED` on all FKs to `applications(application_id)`.
- **Hygiene Leaks:** Zero forbidden strings; verify with `check-fast.ps1` at every checkpoint.
