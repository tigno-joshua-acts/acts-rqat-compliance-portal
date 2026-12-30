# Spec: `epic-2-ched-instrument` (ACTS RQAT Compliance Portal — V1)

- **Module ID:** `epic-2-ched-instrument` ([capability-map.md](file:///c:/2026RQAT/portal/spec/capability-map.md))
- **Jira Epic:** `RQAT-2` (`RQAT-13`, `RQAT-14`, `RQAT-15`, `RQAT-16`)
- **Depends On:** `epic-1-governance-auth` (`RQAT-1`, shipped)
- **Governing Basis:** Official CHED Evaluation Instrument (`Part I` General Requirements + `Part II` Program Requirements), `MORPHE (CMO No. 40, s. 2008)`, `CMO No. 46, s. 2012 (IQAA)`, `CMO No. 09, s. 2013`, `CMO No. 22, s. 2021`, `CMO No. 104, s. 2017`, `RA 10173`, `RA 11313`, `RA 11036`, `RA 8293`, and the 7 Program PSGs in [psg_catalog.json](file:///c:/2026RQAT/.agents/skills/ched-rqat-baseline/references/psg_catalog.json).

---

## Assumptions

ASSUMPTIONS I'M MAKING:
1. **Canonical Reference Source:** Part I (`10` sections), Part II (`12` sections), the `7` Statutory Blockers (`SB-01`..`SB-07`), and the `7` pre-loaded PSGs (`BSCS`, `BSIS`, `BSEMC`, `BSTM`, `BSNEd`, `BSOA`, `BPA`) are seeded directly from [ched_instrument_schema.json](file:///c:/2026RQAT/.agents/skills/ched-rqat-baseline/references/ched_instrument_schema.json) and [psg_catalog.json](file:///c:/2026RQAT/.agents/skills/ched-rqat-baseline/references/psg_catalog.json) via an idempotent migration/seed step.
2. **Reuse Epic 1 Spine:** All endpoints and server-rendered pages reuse `App\Config\Database`, `App\Security\HttpGuard` (CSRF, 8-role RBAC, 5-minute TOTP step-up where required), and `App\Http\LayoutView` under strict `CSP: default-src 'self'`.
3. **Evaluation Scope vs. Later Epics:** Epic 2 stores and evaluates Part I/II section checklists, Lead-vs.-Sibling Part I inheritance, custom PSG catalog entries, the `7` Statutory Blockers, `CMO_DEFICIENCY` vs. `QA_ADVISORY` severity classification, and SAS/Practicum/Clinic statutory sub-checks. Automated curriculum unit/contact-hour math (`RQAT-3`), faculty/library/lab ratio calculators (`RQAT-4`), `.docx`/PDF vault generation (`RQAT-5`), and 5-Gate workflow transitions (`RQAT-6`) remain in their dedicated modules and consume Epic 2's readiness output.
4. **Drive Links as Evidence References:** Part I and Part II rows store canonical Google Drive folder/file URLs (validated `https://` URLs or empty) plus compliance notes rather than binary file uploads in Epic 2.
-> Correct me now or I'll proceed with these.

---

## Objective

Model the exact **CHED Evaluation Instrument (`Part I` + `Part II`)** row-by-row inside the portal so that:
1. Simultaneous program applications share institution-wide **Part I** evidence cleanly through **Lead-vs.-Sibling inheritance** (`"Please refer to <Lead> tool"`), without duplicating institutional evidence maintenance (`RQAT-13`).
2. **Part II** sections (`12` sections from `ADMINISTRATION` through `IPR_POLICY`) are auto-generated per application from an extensible **PSG catalog** pre-loaded with all `7` ACTS programs and mapped to accountable PIC roles (`RQAT-14`).
3. Every deficiency is strictly separated into blocking **`STATUTORY_BLOCKER`** (`SB-01`..`SB-07`, blocking Gate 4 clearance), blocking **`CMO_DEFICIENCY`** (statutory CHED minimums), and non-blocking **`QA_ADVISORY`** (institutional stretch targets such as `>= 15%` library seating or `>= 50 Mbps` bandwidth) (`RQAT-15`).
4. Supplemental **SAS** (`RA 10173` DPO/NPC, `RA 11313` CODI, `RA 11036` Mental Health), **Clinic/Emergency** (`9:00 PM` evening dismissal coverage, Dental & Hospital MOAs), and **Practicum** (`CMO No. 104, s. 2017` GP `2-3` LOIs + IAB Charter vs. GR notarized MOAs + student group accident insurance) sub-checks are tracked inline under their official instrument sections (`RQAT-16`).

---

## Scope & Functional Requirements

### 1. Exact Part I Checklist & Multi-Program Lead Inheritance (`RQAT-13`)
- **10 Canonical Part I Sections:** Seed and generate all `10` Part I sections (`APPLICATION`, `ESTABLISHMENT`, `SITE_OWNERSHIP`, `OCCUPANCY_AND_SAFETY_PERMITS`, `FEASIBILITY`, `OTHER_OPERATIONAL_ASPECTS`, `TUITION_AND_OTHER_FEES`, `LIBRARY_CMO_22_S2021`, `GUIDANCE_AND_SAS_CMO_09_S2013`, `PAYMENT`) per application.
- **Lead-vs.-Sibling Inheritance:**
  - When an application has `lead_application_id IS NOT NULL`, its Part I rows automatically resolve to inherited mode referencing the Lead application (e.g., `"Please refer to BSCS tool"`) while preserving a distinct per-application Drive folder URL field.
  - Updating a Lead application's Part I row status/evidence propagates the effective inherited status to Sibling applications (unless a sibling has an explicit per-tool override note/link).
  - Setting `lead_application_id` rejects self-referencing or chaining a sibling onto another sibling (1-level Lead -> Sibling only).
- **Row Status Tracking:** Each instrument row tracks `PENDING`, `COMPLIED`, or `NOT_COMPLIED`, `drive_url`, `evidence_notes`, `updated_by_officer_id`, and `updated_at`.

### 2. Extensible 7-Program PSG Catalog & Part II Instrument Generator (`RQAT-14`)
- **Database-Backed PSG Catalog (`psg_catalog`):**
  - Pre-loads all `7` ACTS programs (`BSCS`, `BSIS`, `BSEMC`, `BSTM`, `BSNEd`, `BSOA`, `BPA`) with governing CMO basis, institute code, total units, and program-specific Part II metadata from `psg_catalog.json`.
  - Allows `CHAIRPERSON`, `CO_CHAIR_DEAN`, `SECRETARIAT`, or `MIS_ADMIN` (with CSRF + step-up for catalog mutations) to add or update custom CHED PSGs (code, title, CMO basis, total units, custom Part II notes) without code changes.
- **12 Canonical Part II Sections & PIC Mapping:**
  - Creating an application (or invoking generation for an existing Epic 1 application) auto-generates all `12` Part II rows (`ADMINISTRATION`, `FACULTY`, `QUALIFICATIONS_OF_FACULTY`, `LOAD`, `FACULTY_SUPPORT`, `CURRICULUM`, `ADDITIONAL_MATH_REQUIREMENT`, `PRACTICUM_OJT`, `THESIS_CAPSTONE_AND_OBE_SYLLABI`, `LABORATORY`, `COMPLIANCE_OF_HEIS_OBE_ISA`, `IPR_POLICY`).
  - Maps each Part I and Part II section to its accountable `PIC` code (`PIC-01`..`PIC-12`) from the seeded `pic_mappings` table so PICs see their assigned rows directly.

### 3. 7 Non-Negotiable Statutory Blockers & Statutory-vs.-QA Thresholds (`RQAT-15`)
- **7 Statutory Blockers (`SB-01`..`SB-07`):**
  - Tracks per-application status (`UNVERIFIED`, `CLEARED`, `BLOCKED`) for:
    - `SB-01`: Corporate Standing (`SEC` tertiary primary purpose)
    - `SB-02`: Real Estate Tenure (`TCT` or `>= 5` yr registered lease)
    - `SB-03`: Educational Certificate of Occupancy (no provisional letters)
    - `SB-04`: Notarized Omnibus Affidavit (President/Chair)
    - `SB-05`: Full-Time PRC-Licensed Head Librarian (`MLIS/MLS`)
    - `SB-06`: Licensed / Audited FOSS Workstation Software
    - `SB-07`: Zero Photocopied Textbooks (`RA 8293`)
  - Auto-syncs `SB-01`..`SB-03` from Epic 1 `institution_profile` and `statutory_permits` (any missing, expired, or provisional permit forces `BLOCKED`).
- **Severity Classification & Gate 4 Blocker:**
  - Distinguishes `STATUTORY_BLOCKER` (hard auto-denial blocker), `CMO_DEFICIENCY` (CHED statutory minimum failure, e.g., `< 5%` library seating or `< 4 Mbps / 500 students`), and `QA_ADVISORY` (non-blocking institutional target, e.g., `>= 15%` seating or `>= 50 Mbps` bandwidth).
  - Exposes `evaluateApplicationInstrumentReadiness(int $applicationId): array` returning `gate4_eligible` (`false` whenever any `STATUTORY_BLOCKER` is not `CLEARED` or any statutory Part I/II row is `NOT_COMPLIED`), blocker counts, deficiency counts, and advisory counts.

### 4. Supplemental SAS (`RA 10173`/`11313`/`11036`) & Practicum (`CMO 104 s. 2017`) Overlays (`RQAT-16`)
- **Part I SAS Sub-Checks (under `GUIDANCE_AND_SAS_CMO_09_S2013`):**
  - `RA 10173`: Registered Data Protection Officer (DPO) & NPC Certificate
  - `RA 11313`: Safe Spaces Act CODI & Grievance Intake Flowchart
  - `RA 11036`: Institutional Mental Health Policy & Referral Protocol
  - Campus Clinic coverage until `9:00 PM` evening dismissal + active Dental MOA + Notarized Hospital Emergency MOA
- **Part II Practicum Sub-Checks (under `PRACTICUM_OJT`, stage-aware):**
  - `GP` stage: requires `2-3` OJT Letters of Intent (LOIs) + Industry Advisory Board (IAB) Charter.
  - `GR` / `RENEWAL` stage: requires active Notarized OJT MOAs + active Student Group Accident Insurance policy.
  - Missing required sub-checks flag `CMO_DEFICIENCY` on the parent section and appear in the application readiness summary.

---

## Tech Stack

- **Backend:** Native PHP `8.2.12` (`declare(strict_types=1);`, PDO `mysql`, `ATTR_EMULATE_PREPARES => false`).
- **Database:** MySQL 8.0 / MariaDB 10.4+ (`actscolleges_rqat_{dev,test,tst,prod}`, `utf8mb4_unicode_ci`).
- **Frontend:** Server-rendered PHP templates (`LayoutView`) + local CSS/Vanilla JS under `CSP: default-src 'self'`.

---

## Commands

```powershell
# Fast syntax + floor + per-file zero-ISO hygiene check (< 5s)
powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1

# Apply idempotent migrations (including 002_epic2_ched_instrument.sql)
D:\xampp\php\php.exe c:\2026RQAT\portal\scripts\migrate.php --env=test

# Run full test suite against actscolleges_rqat_test
D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php
```

---

## Project Structure (Epic 2 Additions)

```text
c:\2026RQAT\portal\
├── sql/migrations/
│   └── 002_epic2_ched_instrument.sql   # psg_catalog, checklist rows, statutory_blockers, supplemental subchecks
├── src/
│   ├── Domain/
│   │   ├── PsgCatalogService.php       # 7-PSG seed/lookup + extensible custom PSG CRUD
│   │   └── InstrumentEngineService.php # Part I/II generation, Lead/Sibling inheritance, SB-01..07, SAS/OJT overlays
│   └── Http/
│       └── InstrumentController.php    # /instrument, /psg-catalog SSR UI + CSRF/RBAC/step-up handlers
└── tests/Integration/
    └── InstrumentEngineTest.php        # Integration + live HTTP coverage for RQAT-13..16
```

---

## Code Style

```php
<?php
declare(strict_types=1);

namespace App\Domain;

final class InstrumentEngineService
{
    public function evaluateReadiness(int $applicationId): array
    {
        // Separates STATUTORY_BLOCKER (blocks Gate 4) from QA_ADVISORY (non-blocking).
        return [
            'gate4_eligible' => false,
            'statutory_blockers' => [],
            'cmo_deficiencies' => [],
            'qa_advisories' => [],
        ];
    }
}
```

---

## Testing Strategy

- **Automated Integration & Abuse-Case Suite (`tests/run.php`):**
  - Verifies 10 Part I rows and 12 Part II rows are generated per application with PIC mappings (`PIC-01`..`PIC-12`).
  - Verifies Lead -> Sibling Part I inheritance (`"Please refer to BSCS tool"`), propagation of Lead evidence updates, and rejection of self-parenting or 2-hop sibling chains.
  - Verifies all `7` PSGs load from `psg_catalog.json` and adding a custom PSG via `PsgCatalogService` auto-generates Part II rows without code edits.
  - Verifies `SB-01`..`SB-07` block `gate4_eligible`, including sync with Epic 1 provisional LGU occupancy permit (`SB-03`), while `QA_ADVISORY` items do not block Gate 4.
  - Verifies GP vs. GR Practicum (`2-3` LOIs + IAB Charter vs. notarized MOAs + student group accident insurance) and SAS (`RA 10173`, `RA 11313`, `RA 11036`, `9:00 PM` clinic) sub-checks.
  - Verifies RBAC (`MOCK_EVALUATOR_READONLY` gets `403` on mutations, `PIC` can only update assigned sections or authorized roles, CSRF `403` on missing token).

---

## Boundaries

- **Always do:** Enforce `declare(strict_types=1);`, PDO prepared statements, `HttpGuard::requireCsrf` + `HttpGuard::requireRole`, `check-fast.ps1`, and zero-ISO hygiene (`finding_count: 0`).
- **Ask first:** Modifying `ched_instrument_schema.json` or `psg_catalog.json` baseline rules, or adding external dependencies.
- **Never do:** Expose ISO terms or clause numbers, store unvalidated raw SQL, allow `MOCK_EVALUATOR_READONLY` to mutate checklist rows, or bypass `STATUTORY_BLOCKER` checks.

---

## Success Criteria

1. `002_epic2_ched_instrument.sql` applies cleanly and idempotently on `actscolleges_rqat_test` and `actscolleges_rqat_dev`.
2. All 4 stories (`RQAT-13`, `RQAT-14`, `RQAT-15`, `RQAT-16`) pass automated integration and HTTP tests in `tests/run.php`.
3. `check-fast.ps1` (including per-file `rqat_engine.py audit`) exits `0` with `finding_count: 0`.

---

## Out of Scope (Deferred)

- Comparative Curriculum builder, `1:1`/`1:3` contact-hour math, and 4-year OBTLP / 6-deliverable OBE-ISA tracking (`RQAT-3` / `epic-3-curriculum-obe`).
- Dean/Chair recency calculator, faculty quorum/load validator, and `CMO 22 s. 2021` library/GPU calculators (`RQAT-4` / `epic-4-quantitative-calculators`).
- `.docx` / `.xlsx` / Read-Only PDF Vault & 5-Gate workflow transitions (`RQAT-5`, `RQAT-6`).

---

## Open Questions

None — all Epic 2 rules are defined by [ched_instrument_schema.json](file:///c:/2026RQAT/.agents/skills/ched-rqat-baseline/references/ched_instrument_schema.json) and [psg_catalog.json](file:///c:/2026RQAT/.agents/skills/ched-rqat-baseline/references/psg_catalog.json).
