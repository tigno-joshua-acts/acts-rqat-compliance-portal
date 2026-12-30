# Spec: `epic-4-quantitative-calculators` (ACTS RQAT Compliance Portal — V1)

- **Module ID:** `epic-4-quantitative-calculators` ([capability-map.md](file:///c:/2026RQAT/portal/spec/capability-map.md))
- **Jira Epic:** `RQAT-4` (`RQAT-21`, `RQAT-22`, `RQAT-23`, `RQAT-24`)
- **Depends On:** `epic-1-governance-auth` (`RQAT-1`, shipped), `epic-2-ched-instrument` (`RQAT-2`, shipped), `epic-3-curriculum-obe` (`RQAT-3`, shipped)
- **Governing Basis:** Official CHED Evaluation Instrument `Part I` (`LIBRARY_CMO_22_S2021`) and `Part II` (`ADMINISTRATION`, `FACULTY`, `QUALIFICATIONS_OF_FACULTY`, `LOAD`, `FACULTY_SUPPORT`, `LABORATORY`), `MORPHE (CMO No. 40, s. 2008)`, `CMO No. 22, s. 2021 (Academic Libraries)`, `CMO No. 25, s. 2015 (ITE)`, `CMO No. 02, s. 2014 (BSEMC)`, and `psg_catalog.json`.

---

## Assumptions

ASSUMPTIONS I'M MAKING:
1. **Reuse Epic 1/2/3 Spine:** All endpoints and server-rendered pages reuse `App\Config\Database`, `App\Security\HttpGuard`, `App\Http\LayoutView` (`CSP: default-src 'self'`), `App\Domain\PsgCatalogService`, and `curriculum_courses` from Epic 3 where course units/contact hours are referenced.
2. **Severity Split Alignment:** All statutory CHED/MORPHE/CMO-22 minimums (`3,000`/`5,000` titles, `>= 5%` seating, `>= 4 Mbps/500`, `24u/30h` load, `3-FT` quorum, `40%` FT share, `60%`/`30%` BSCS) emit `CMO_DEFICIENCY` (blocking); institutional stretch targets (`>= 15%` seating, `>= 50 Mbps`) emit `QA_ADVISORY` (non-blocking).
3. **Cross-Program Faculty Identity:** Faculty members are stored in an institution-wide `faculty_members` table keyed by `faculty_code` (or employee ID) so the engine can enforce non-double-counting of `quorum_home_application_id` across simultaneous programs.
4. **Scope Boundary with Epic 6:** This module computes and returns deterministic readiness flags (`passed`, `deficiencies`, `advisories`, `pre_issuance_blocked`); Gate 4 / 5-Gate workflow transitions remain in `epic-6-committee-workflow` (`RQAT-6`).
-> Correct me now or I'll proceed with these.

---

## Objective

Build the **Faculty, Workload, Library & Laboratory Quantitative Calculators** inside `/calculators` so HR Officers, Deans, the VPAA, Head Librarian, and MIS Head can verify every quantitative MORPHE, PSG, and `CMO No. 22, s. 2021` threshold in real time:
1. Verify Dean and Program Chair qualifications, recency windows (`3/5` Master's or `10/12` allied Doctorate), name-spelling consistency, and GP-to-Pre-Issuance contract/resignation gates (`RQAT-21`).
2. Prevent cross-program FT faculty double-counting and compute `>= 3` dedicated FT quorum, `>= 40%` FT unit share, `BSCS` `>= 60%` CS-degree & `>= 30%` FT MSCS shares, plus GE Master's-in-major and PE loading (`RQAT-22`).
3. Enforce dual `<= 24u` AND `<= 30 contact hrs/wk` limits, `<= 4` preps, `<= 6h` overload, Dean `<= 9h`, Chair `<= 12h`, `>= 4h/wk` class-day consultation, outside-teaching permits, and `1 PC per 3 FTE + 1 per admin` (`RQAT-23`).
4. Compute `CMO No. 22, s. 2021` library collection/seating/staffing tiers and IT/BSEMC GPU laboratory ratios including GP PO/Undertaking vs. GR physical commissioning (`RQAT-24`).

---

## Scope & Functional Requirements

### 1. Dean & Program Chair Qualification & Recency Verifier (`RQAT-21`)
- **Leadership Records (`program_leadership`):**
  - Role `DEAN` or `PROGRAM_CHAIR` per `application_id`.
  - Enforces a single unambiguous `PROGRAM_CHAIR` per `application_id` (unique `(application_id, role)` or explicit conflict flag if duplicated).
  - Tracks: `full_name`, `highest_degree`, `so_cav_verified`, `prc_license_no`, `prc_required`, `non_ft_elsewhere_cleared`, `name_spelling_consistent` (TOR/Diploma/CV match), `recency_route` (`MASTERS_3_IN_5` | `ALLIED_DOCTORATE_10_IN_12`), `relevant_years_in_window`, `letter_of_commitment_filed`, `notarized_contract_filed`, `prior_resignation_filed`.
  - Validates `MASTERS_3_IN_5` (`relevant_years_in_window >= 3`) or `ALLIED_DOCTORATE_10_IN_12` (`>= 10`).
  - At `GP`, requires `letter_of_commitment_filed = 1`; at `PRE_ISSUANCE`/`RENEWAL`/`GR`, blocks Permit Issuance unless `notarized_contract_filed = 1` AND `prior_resignation_filed = 1`.

### 2. Disaggregated Faculty Quorum, `40%` FT & `60%` CS / `30%` MSCS Engine (`RQAT-22`)
- **Faculty & Assignments (`faculty_members`, `faculty_assignments`):**
  - `faculty_members`: `faculty_code`, `full_name`, `employment_type` (`FT` | `PT`), `degree_tier` (`BS` | `MASTERS` | `MSCS` | `DOCTORATE`), `degree_field`, `is_cs_degree`, `is_ge_faculty`, `is_pe_faculty`, `fixed_ft_pay`, `outside_teaching_permit_filed`, `quorum_home_application_id`, `consultation_hrs_wk`, `consultation_days`, `admin_role` (`NONE` | `DEAN` | `CHAIR`).
  - `faculty_assignments`: `application_id`, `faculty_id`, `course_code`, `term_label`, `units`, `contact_hrs_wk`, `prep_code`, `course_category` (`CORE_PROF` | `GE` | `PE`).
- **Automated Quorum & Share Rules:**
  - Blocks assigning a `FT` faculty member as dedicated quorum for more than one program (`quorum_home_application_id` uniqueness; attempting to claim a second program throws/flags double-count violation).
  - Verifies `>= 3` dedicated `FT` faculty per program.
  - Computes 2-year `CORE_PROF` FT unit share (`>= 40%`).
  - For `BSCS`: computes CS-degree teaching share (`>= 60%`) and FT `MSCS` faculty share (`>= 30%`).
  - Validates GE Matrix (`100%` of `is_ge_faculty` hold `MASTERS`/`DOCTORATE` and `fixed_ft_pay = 1` for FT GE) and PE instructor loading (`PE` assignments staffed by PE-qualified instructors).

### 3. Dual `24u / 30h` Teaching Load, Consultation & `1:3` Faculty PC Validator (`RQAT-23`)
- **Individual Load Limits (evaluated per `faculty_id` across all assigned courses):**
  - `total_units <= 24.0` AND `total_contact_hrs_wk <= 30.0` (catches `21u / 35h` as `CMO_DEFICIENCY`).
  - Distinct preparations `<= 4` (`prep_code` count).
  - Overload contact hours `<= 6.0` (beyond `18.0` standard FT load, or explicit overload field `<= 6.0`).
  - Administrator caps: `DEAN` `<= 9.0` contact hrs/wk; `CHAIR` `<= 12.0` contact hrs/wk.
  - Consultation: `>= 4.0` hrs/wk on class days (`MON`–`FRI` / `MON`–`SAT` excluding weekend-only `SAT`/`SUN` schedules).
  - Part-time / concurrent staff (`PT`) require `outside_teaching_permit_filed = 1`.
- **Faculty Room PC Inventory (`facility_pc_inventory`):**
  - Tracks `faculty_room_pcs` against `fte_faculty_count` and `admin_headcount`.
  - Requires `faculty_room_pcs >= ceil(fte_faculty_count / 3) + admin_headcount`.

### 4. `CMO 22 s. 2021` Library & Specialized GPU/Lab Calculators (`RQAT-24`)
- **Library Calculator (`library_assessments` per `application_id`):**
  - Inputs: `student_population`, `titles_count`, `filipiniana_titles`, `last_5yr_titles`, `prof_courses_count`, `books_per_prof_course_min`, `journals_count`, `periodicals_count`, `seating_capacity`, `ft_librarians`, `ft_library_staff`, `e_db_active`, `collection_policy_5pt`, `consortia_moa_notarized`.
  - Statutory checks (`CMO_DEFICIENCY`):
    - Titles `>= 3,000` (`GP`) / `>= 5,000` (`GR`).
    - Filipiniana `>= 10%` of titles; 5-year currency `>= 20%` of titles.
    - `>= 5` books per professional course, `>= 3` professional journals, `>= 50` periodicals.
    - Seating `>= 5%` of `student_population` (plus `QA_ADVISORY` if `< 15%`).
    - Staffing tier: `<= 1,000` students requires `1 FT librarian + 1 FT staff`; each additional `3,000` (or fraction) adds `+1 FT librarian + 3 FT staff`.
    - Requires `e_db_active = 1`, `collection_policy_5pt = 1`, `consortia_moa_notarized = 1`.
- **Laboratory & GPU Calculator (`lab_assessments` per `application_id`):**
  - Inputs: `student_population`, `total_workstations`, `largest_lab_class_size`, `lab_room_workstations`, `bandwidth_mbps`, `bsemc_gpu_compliant`, `gpu_po_signed`, `gpu_delivery_scheduled`, `gpu_undertaking_notarized`, `gpu_physically_commissioned`.
  - Statutory checks:
    - Population terminal ratio `<= 5.0` (`total_workstations >= ceil(student_population / 5)`).
    - Class ratio `1:1` (`lab_room_workstations >= largest_lab_class_size`).
    - Bandwidth `>= 4.0 * ceil(student_population / 500)` Mbps statutory floor (plus `QA_ADVISORY` if `< 50` Mbps).
    - `BSEMC` GPU labs: at `GP`, accepts either `gpu_physically_commissioned = 1` OR (`gpu_po_signed = 1 && gpu_delivery_scheduled = 1 && gpu_undertaking_notarized = 1`); at `GR`, requires `gpu_physically_commissioned = 1`.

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
├── sql/migrations/005_epic4_quantitative_calculators.sql
├── src/Domain/
│   ├── LeadershipFacultyService.php
│   ├── LoadInventoryService.php
│   └── LibraryLabCalculatorService.php
├── src/Http/
│   └── CalculatorController.php
└── tests/Integration/
    ├── LeadershipFacultyTest.php
    ├── LoadInventoryTest.php
    ├── LibraryLabCalculatorTest.php
    └── CalculatorHttpTest.php
```

---

## Code Style & Testing Strategy

- Strict types (`declare(strict_types=1);`), prepared statements only, zero `@` suppression, zero external dependencies, strict CSP (`default-src 'self'`), zero forbidden terminology.
- Unit/Integration tests cover:
  - `LeadershipFacultyTest`: `3/5` & `10/12` recency, GP-vs.-Pre-Issuance contract/resignation gate, cross-program FT double-count prevention, `>= 3` FT quorum, `>= 40%` FT share, BSCS `60%`/`30%`, GE Master's-in-major.
  - `LoadInventoryTest`: `21u / 35h` contact-hour breach, `> 4` preps, `> 6h` overload, Dean `<= 9h`, Chair `<= 12h`, weekend-only consultation rejection, outside-teaching permit, and `1:3 + admin` PC inventory.
  - `LibraryLabCalculatorTest`: `3,000`/`5,000` titles, `10%` Filipiniana, `20%` currency, `5%` vs `15%` seating, staffing tiers (`1,000` vs `4,000`), `1:5` & `1:1` lab ratios, `4 Mbps/500` vs `50 Mbps`, and BSEMC GPU GP-PO vs GR-commissioned rules.
  - `CalculatorHttpTest`: authenticated CRUD + CSRF checks on `/calculators*`.

---

## Boundaries

- **Always do:** Run `check-fast.ps1` and `tests/run.php` after every slice; enforce RBAC + CSRF on all POST routes; keep `finding_count: 0`.
- **Ask first:** Modifying Epic 1/2/3 tables or adding external dependencies.
- **Never do:** Suppress errors with `@`, use `mail()`, bypass CSRF/RBAC, or leak forbidden terminology.

---

## Success Criteria

1. Migration `005_epic4_quantitative_calculators.sql` applies cleanly on `dev` and `test`.
2. Leadership & Faculty engine enforces `3/5` & `10/12` recency, GP-vs.-Pre-Issuance contract/resignation gates, single Program Chair, zero FT double-counting, `>= 3` FT quorum, `>= 40%` FT share, and BSCS `60%`/`30%` shares.
3. Load & PC calculator enforces dual `24u/30h` caps, `<= 4` preps, `<= 6h` overload, Dean/Chair caps, class-day consultation, outside permits, and `1:3 + admin` PC inventory.
4. Library & Lab calculator enforces all `CMO 22 s. 2021` collection/seating/staffing tiers and IT/BSEMC GPU lab ratios.
5. `check-fast.ps1` (`finding_count: 0`) and all `tests/run.php` tests pass.

---

## Out of Scope (Deferred)

- Automated TOR/Diploma/PO PDF OCR extraction (deferred to V2; V1 tracks structured verification fields).
- Gate 4 / 5-Gate workflow transition enforcement (covered next in `epic-6-committee-workflow` / `RQAT-6`).

---

## Open Questions

None — all thresholds trace directly to `RQAT-21`–`RQAT-24`, `MORPHE`, `CMO No. 22, s. 2021`, and `psg_catalog.json`.
