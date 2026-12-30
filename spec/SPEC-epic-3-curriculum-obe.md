# Spec: `epic-3-curriculum-obe` (ACTS RQAT Compliance Portal — V1)

- **Module ID:** `epic-3-curriculum-obe` ([capability-map.md](file:///c:/2026RQAT/portal/spec/capability-map.md))
- **Jira Epic:** `RQAT-3` (`RQAT-17`, `RQAT-18`, `RQAT-19`, `RQAT-20`)
- **Depends On:** `epic-1-governance-auth` (`RQAT-1`, shipped), `epic-2-ched-instrument` (`RQAT-2`, shipped), `epic-5-artifact-vault-hygiene` (`RQAT-5`, shipped)
- **Governing Basis:** Official CHED Evaluation Instrument `Part II` (`CURRICULUM`, `ADDITIONAL_MATH_REQUIREMENT`, `PRACTICUM_OJT`, `THESIS_CAPSTONE_AND_OBE_SYLLABI`, `LABORATORY`, `COMPLIANCE_OF_HEIS_OBE_ISA`, `IPR_POLICY`), `MORPHE (CMO No. 40, s. 2008)`, `CMO No. 46, s. 2012 (IQAA)`, `CMO No. 20, s. 2013 (New GE)`, `CMO No. 39, s. 2021 (PATHFIT)`, `RA 9163 (NSTP)`, `CMO No. 01/02, s. 2019 (Peace/IP Studies)`, `RA 8293 (IP Code)`, and `psg_catalog.json`.

---

## Assumptions

ASSUMPTIONS I'M MAKING:
1. **Reuse Epic 1/2/5 Spine:** All endpoints and server-rendered pages reuse `App\Config\Database`, `App\Security\HttpGuard` (CSRF, 8-role RBAC, TOTP step-up where required), `App\Http\LayoutView` under strict `CSP: default-src 'self'`, `App\Domain\PsgCatalogService`, and `App\Domain\InstrumentEngineService`.
2. **Program-Scoped Curriculum & OBE:** Every curriculum prospectus, room/section schedule, OBTLP tracker, 6-deliverable OBE/ISA checklist, and IPR manual record is scoped to an `application_id` (which already carries `program_code` and `application_stage`).
3. **Institutional Courses Separation:** Institutional mission courses (e.g., `STP 1-8`) are explicitly flagged `is_institutional = 1` (`INSTITUTIONAL` cluster) so they remain visible in the prospectus and count toward student load without inflating CHED-required GE/Core/Elective unit totals.
4. **Printable / CSV Schedule Export:** Room & lab utilization schedules export via deterministic server-rendered HTML print view and RFC 4180 CSV download (`text/csv`) with zero external dependencies; `.docx`/PDF vault artifacts continue using `epic-5-artifact-vault-hygiene`.
5. **Scope Boundary with Epic 4 & Epic 6:** Faculty load ratios (`12u/24u`), library holdings/seating ratios, and laboratory equipment/ratio calculators remain in `epic-4-quantitative-calculators` (`RQAT-4`). 5-Gate workflow transitions and Gate 4 clearance enforcement remain in `epic-6-committee-workflow` (`RQAT-6`), consuming Epic 3 readiness summaries.
-> Correct me now or I'll proceed with these.

---

## Objective

Build the **Curriculum, OBE Syllabi & Contact-Hour Validation Engine** inside `/curriculum` so Program Chairs, College Deans, the Registrar, IQAA Lead, and Research Coordinator can:
1. Construct semester-by-semester comparative CHED-vs.-HEI prospectuses that automatically verify `36u` New GE (`24u` Core + `9u` Electives + `3u` Rizal), `8u` PATHFIT (`2u Lec`), `6u` NSTP with specified component, Peace/IP Studies, PSG core/elective/math/track rules, and prerequisite/corequisite chains (`RQAT-17`).
2. Enforce `1:1` Lecture (`18 hrs/sem`) and `1:3` Laboratory (`54 hrs/sem`) contact-hour math, reject invalid `PATHFIT` encodings, detect classroom/lab double-booking across existing and incoming sections, and export signed utilization schedules (`RQAT-18`).
3. Track 4-year OBTLP completeness (`Years 1-4` required at `GP` by default), Course-to-PO (`I/P/D`) mapping, aligned performance indicators, rubrics, signatures, and title-to-content alignment (`RQAT-19`).
4. Track the 6 program-specific CHED OBE/ISA deliverables (preventing shared generic Assessment/CQI drafts across programs) and the BOT-approved IPR Policy & Manual (`RQAT-20`).

---

## Scope & Functional Requirements

### 1. Comparative CHED-vs.-HEI Curriculum Builder (`RQAT-17`)
- **Prospectus Course Entries (`curriculum_courses`):**
  - Fields: `application_id`, `year_level` (`1`..`4`), `semester` (`1`, `2`, `SUMMER`), `course_code`, `course_title`, `course_cluster` (`GE_CORE`, `GE_ELECTIVE`, `GE_RIZAL`, `PE_PATHFIT`, `NSTP`, `PEACE_IP`, `PSG_CORE`, `PSG_ELECTIVE`, `ADDITIONAL_MATH`, `DOMAIN_COURSE`, `OJT_PRACTICUM`, `THESIS_CAPSTONE`, `INSTITUTIONAL`), `lec_units`, `lab_units`, `total_units`, `scheduled_contact_hours_wk`, `nstp_component` (`CWTS`, `ROTC`, `LTS`, or `NULL`), `emc_track` (`GD`, `DAT`, or `NULL`), `prereq_codes` (comma-separated), `coreq_codes` (comma-separated), `is_institutional`.
- **Automated Comparative Verification:**
  - Separates `is_institutional = 1` courses from CHED-required totals.
  - Verifies New GE `= 36.0u` (`GE_CORE = 24.0u`, `GE_ELECTIVE = 9.0u`, `GE_RIZAL = 3.0u`).
  - Verifies `PE_PATHFIT = 8.0u` (`2u Lec` per course, `0u Lab`).
  - Verifies `NSTP = 6.0u` with `nstp_component` explicitly specified (`CWTS`/`ROTC`/`LTS`).
  - Verifies Peace/IP Studies (`PEACE_IP` course or integrated marker) is present.
  - Verifies PSG-specific rules from `psg_catalog`:
    - `BSCS`: `ADDITIONAL_MATH >= 3.0u`, `PSG_ELECTIVE >= 9.0u` (algorithm/theory electives), and OJT/Capstone prerequisite ratio `>= 70%`.
    - `BSIS`: `PSG_ELECTIVE >= 12.0u`, `DOMAIN_COURSE` business domain coverage, and OJT/Capstone prerequisite ratio `>= 70%`.
    - `BSEMC`: declared `GD` or `DAT` track, `>= 5` core EMC courses, `PSG_ELECTIVE >= 15.0u`, and OJT/Capstone prerequisite ratio `>= 80%`.
    - Other PSGs (`BSTM`, `BSNEd`, `BSOA`, `BPA`, custom): checks `ge_units`, `pe_units`, `nstp_units`, and OJT/Capstone presence.
  - Validates prerequisite chains (every listed prerequisite exists in an earlier term) and corequisite chains (exists in the same or earlier term), flagging missing or out-of-order links.

### 2. `1:1`/`1:3` Contact-Hour & Master Classroom Utilization Calculator (`RQAT-18`)
- **Contact-Hour Formula:**
  - Required weekly contact hours = `(lec_units * 1) + (lab_units * 3)` (`18 hrs/sem` per Lec unit, `54 hrs/sem` per Lab unit).
  - Flags any course where `scheduled_contact_hours_wk < required_contact_hours_wk` (e.g., `2 Lec + 1 Lab` with `< 5` hrs/wk) as `CMO_DEFICIENCY`.
  - Rejects on save (validation error) any `PE_PATHFIT` course encoded with `lab_units > 0` or `lec_units >= 3`.
- **Master Rooms & Section Utilization (`campus_rooms`, `room_schedules`):**
  - Registers campus rooms (`room_code`, `room_type` `CLASSROOM`|`LAB`, `capacity`).
  - Maps section schedules (`application_id`, `course_id`, `room_id`, `section_code`, `cohort_type` `EXISTING`|`INCOMING`, `day_of_week`, `start_time`, `end_time`, `signed_by`).
  - Detects overlapping time-slot conflicts on the same `room_id` + `day_of_week` and flags capacity overruns.
  - Computes per-room weekly scheduled hours and utilization % (against standard institutional operating hours, e.g., `78` hrs/wk `07:00-20:00` Mon-Sat).
  - Provides CSV download (`/curriculum/utilization/export`) and printable schedule view.

### 3. 4-Year OBTL Syllabus & Rubric Completeness Tracker (`RQAT-19`)
- **Course-to-PO Curriculum Map (`curriculum_po_maps`):**
  - Maps `curriculum_courses` to Program Outcomes (`po_code`, `level` `I`|`P`|`D`).
- **OBTLP Records (`obtl_syllabi`):**
  - Tracks one OBTLP record per `curriculum_course_id`: `po_mapped`, `performance_indicators_aligned`, `rubrics_attached`, `prepared_by_name`, `prepared_by_signed`, `content_matches_title`, `drive_url`, `regional_rollout_override_note`.
  - At `GP`, requires completed, signed, rubric-backed, title-matched, and PO-mapped OBTLPs for all `Years 1-4` courses by default (only allowing Years 2-4 deferral if an explicit `regional_rollout_override_note` is recorded).
  - Flags unmapped Course Outcomes, missing rubrics, blank `Prepared by` signatures, and title-to-content mismatches.

### 4. OBE/ISA Handbook 6-Deliverable & IPR Manual Builder (`RQAT-20`)
- **6 Program-Specific OBE/ISA Deliverables (`obe_isa_deliverables`):**
  - Auto-initializes the `6` canonical deliverables per application:
    1. `PROGRAM_OUTCOMES`
    2. `CURRICULUM_MAP_IPD`
    3. `PERFORMANCE_INDICATORS`
    4. `OBTLP_SET`
    5. `PROGRAM_ASSESSMENT_SYSTEM`
    6. `PROGRAM_CQI_MANUAL` (tracks `cqi_calendar_present` and `linked_assessment_deliverable_id`)
  - Enforces program uniqueness: rejects/flags `PROGRAM_ASSESSMENT_SYSTEM` or `PROGRAM_CQI_MANUAL` if its `drive_url` or `content_fingerprint` duplicates another program's deliverable (preventing one shared generic draft across programs).
- **BOT-Approved IPR Policy & Manual (`ipr_manual_records`):**
  - Tracks per application: `bot_resolution_no`, `president_signed`, `toc_clean`, `disclosure_forms_attached`, `open_source_cc_rules_present`, `drive_url`.
  - Flags any missing BOT resolution, missing President signature, unclean TOC, missing disclosure forms, or missing open-source/Creative Commons citation rules.

---

## Tech Stack & Commands

- **Backend:** Native PHP `8.2.12` (`declare(strict_types=1);`, PDO `mysql`, `ATTR_EMULATE_PREPARES => false`).
- **Database:** MySQL 8.0 / MariaDB 10.4+ (`actscolleges_rqat_{dev,test,tst,prod}`, `utf8mb4_unicode_ci`).
- **Commands:**
  - Migrate Dev: `php c:\2026RQAT\portal\scripts\migrate.php --env=dev`
  - Fast Check: `powershell -NoProfile -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
  - Full Test Suite: `php c:\2026RQAT\portal\tests\run.php`
  - Hygiene Audit: `python c:\2026RQAT\.agents\skills\rqat-artifact-and-audit-engine\scripts\rqat_engine.py audit --path c:\2026RQAT\portal`

---

## Project Structure (Additions)

```
portal/
├── sql/migrations/004_epic3_curriculum_obe.sql
├── src/Domain/
│   ├── CurriculumService.php
│   ├── UtilizationService.php
│   └── ObeIprService.php
├── src/Http/
│   └── CurriculumController.php
└── tests/
    ├── Unit/
    │   ├── CurriculumValidationTest.php
    │   ├── ContactHourUtilizationTest.php
    │   └── ObtlObeIprTest.php
    └── Integration/
        └── CurriculumHttpTest.php
```

---

## Code Style

```php
<?php

declare(strict_types=1);

namespace App\Domain;

final class CurriculumService
{
    public static function requiredContactHoursPerWeek(float $lecUnits, float $labUnits): float
    {
        return ($lecUnits * 1.0) + ($labUnits * 3.0);
    }
}
```

- Strict types in every file (`declare(strict_types=1);`), prepared statements only, zero `@` suppression, zero external dependencies, strict CSP (`default-src 'self'`), and zero forbidden terminology.

---

## Testing Strategy

- **Unit Tests:**
  - `CurriculumValidationTest`: verifies `36u` GE breakdown, `8u` PATHFIT, `6u` NSTP with component, Peace/IP, institutional course exclusion (`STP 1-8`), `BSCS`/`BSIS`/`BSEMC` PSG cluster rules + `70%`/`80%` OJT thresholds, and prerequisite/corequisite chain validation.
  - `ContactHourUtilizationTest`: verifies `1:1`/`1:3` contact-hour math, flags `< 5` hrs/wk on `2 Lec + 1 Lab`, rejects `PATHFIT` Lab or `3 Lec`, detects room time-slot conflicts across `EXISTING` + `INCOMING` sections, and verifies CSV schedule export.
  - `ObtlObeIprTest`: verifies `Years 1-4` OBTLP completeness at `GP` (with explicit rollout override), Course-to-PO `I/P/D` link, rubric/signature/mismatch flags, 6 OBE/ISA deliverables + non-shared Assessment/CQI Manual guard, and IPR Manual BOT/President/TOC/disclosure/CC checks.
- **Integration / HTTP Tests:**
  - `CurriculumHttpTest`: authenticated CRUD + CSRF checks on `/curriculum`, `/curriculum/courses`, `/curriculum/utilization`, `/curriculum/utilization/export`, `/curriculum/obtl`, and `/curriculum/obe-ipr`.

---

## Boundaries

- **Always do:** Run `check-fast.ps1` and `tests/run.php` after every slice; validate RBAC + CSRF on all POST routes; keep zero-ISO hygiene (`finding_count: 0`).
- **Ask first:** Changing existing Epic 1/2/5 tables or adding any external PHP/Python dependency.
- **Never do:** Suppress errors with `@`, use `mail()`, bypass CSRF/RBAC, or leak forbidden terminology.

---

## Success Criteria

1. Migration `004_epic3_curriculum_obe.sql` applies cleanly on both `dev` and `test` databases.
2. Comparative curriculum validator accurately verifies `36u` GE, `8u` PATHFIT, `6u` NSTP, Peace/IP, institutional course separation, `BSCS`/`BSIS`/`BSEMC` PSG rules, and prerequisite/corequisite chains.
3. Contact-hour & utilization calculator enforces `1:1`/`1:3` math, rejects invalid `PATHFIT` encodings, detects room schedule conflicts across existing + incoming cohorts, and exports signed CSV/printable schedules.
4. 4-year OBTLP tracker enforces `Years 1-4` at `GP` (unless explicit rollout override is logged) and flags unmapped outcomes, missing rubrics, blank signatures, and title/content mismatches.
5. OBE/ISA & IPR builder tracks all 6 deliverables per program, blocks shared generic Assessment/CQI drafts across programs, and verifies BOT Resolution, President signature, TOC, disclosure forms, and open-source/CC rules.
6. `check-fast.ps1` passes with `0` lint errors and `finding_count: 0`, and all unit + HTTP integration tests pass.

---

## Out of Scope (Deferred)

- Automated syllabus `.docx` parsing/OCR (deferred to V2; V1 tracks structured OBTLP metadata + Drive URL).
- Faculty load `12u/24u`, library, and lab ratio calculators (covered next in `epic-4-quantitative-calculators` / `RQAT-4`).

---

## Open Questions

None — all requirements trace directly to `RQAT-17`, `RQAT-18`, `RQAT-19`, `RQAT-20` and `psg_catalog.json`.
