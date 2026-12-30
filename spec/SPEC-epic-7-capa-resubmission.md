# Spec: `epic-7-capa-resubmission` (ACTS RQAT Compliance Portal — V1)

- **Module ID:** `epic-7-capa-resubmission` ([capability-map.md](file:///c:/2026RQAT/portal/spec/capability-map.md))
- **Jira Epic:** `RQAT-7` (Stories 7.1–7.4 / `RQAT-33`–`RQAT-36`)
- **Depends On:** `epic-1-governance-auth`, `epic-2-ched-instrument`, `epic-5-artifact-vault-hygiene`, `epic-6-committee-workflow`
- **Governing Basis:** `MORPHE (CMO No. 40, s. 2008)`, `CMO No. 46, s. 2012 (IQAA)`, CHED-NCR Evaluation Instrument Part I & II, and ACTS RQAT Compliance Committee Gate C & Resubmission Packet protocols.

---

## Assumptions

ASSUMPTIONS I'M MAKING:
1. **Reuse Existing Spine:** All endpoints and server-rendered pages reuse `App\Config\Database`, `App\Security\HttpGuard`, `App\Http\LayoutView` (`CSP: default-src 'self'`), `App\Domain\InstrumentEngineService`, `App\Domain\HygieneScannerService`, and `App\Domain\ArtifactVaultService`.
2. **Offline-Safe Link & Staging Hygiene:** Repository staging validation (`Story 7.3`) verifies local staged file existence, non-zero byte size, valid PDF/OOXML headers via `HygieneScannerService`, non-empty canonical folder coverage, and URL syntactic/access-mode checks (`https://` and explicit `Viewer` / `VIEWER_VERIFIED` flag) without requiring outbound internet calls from the PHP server.
3. **In-Portal CAPA & Directive Generation:** Per-person directives (`ACTS-YYYY-LTR-NNN`), Attachment A checklists, Formal Compliance Cover Letters, Omnibus Affidavits, Document Access Directories, and pre-filled CHED Evaluation Instrument link tables are rendered/exported in-portal (HTML/CSV/controlled `.docx` via `ArtifactVaultService`, zero outbound email).
-> Correct me now or I'll proceed with these.

---

## Objective

Build the **Post-RQAT Deficiency Remediation (CAPA) & Resubmission Packet Builder** inside `/capa` so the Secretariat, Accreditation Focal Person, MIS Head, PICs, Co-Chair, and VPAA can:
1. Ingest CHED-NCR RQAT Evaluation findings (`Held in Abeyance` / deficiency notices) with exact `Part I`/`Part II` row and page citations, split multi-part remarks into atomic CAPA deliverables (`F-01`..`F-NN`) with Lead + Joint PICs and target dates, and log CHED-side template errata notes (Story 7.1).
2. Generate per-person Compliance Directives (`ACTS-YYYY-LTR-NNN`) and Attachment A Granular Checklists (`ACTS-QA-FM-002` layout) tracking `Draft -> Signed -> GDrive` per finding ID and surfacing overdue/bottleneck items (Story 7.2).
3. Validate canonical folder staging (zero empty folders, zero 0-byte/corrupt files, verified `Viewer` access), generate the Formal Compliance Cover Letter (with errata notes & OR attachments), fresh Omnibus Affidavit, Document Access Directory, and pre-filled CHED Evaluation Instrument `"DOCUMENTS REQUIRED"` link table (Story 7.3).
4. Run a **Mock RQAT Walkthrough** scorecard (`Complied` / `Not Complied` + remarks across Part I & Part II) and issue a signed **Pre-Submission Quality Audit & Cloud Directory Hardening Report (Gate C)** that blocks final resubmission packet export whenever any mock-walkthrough blocker or staging hygiene failure remains open (Story 7.4).

---

## Scope & Functional Requirements

### 1. RQAT Evaluation Tool Ingestion & Atomic Finding Decomposition (Story 7.1)
- **Evaluation Sessions (`rqat_evaluations`):**
  - Captures `application_id`, `ched_reference_no`, `evaluation_date`, `evaluators_list`, `overall_action` (`HELD_IN_ABEYANCE` | `FOR_COMPLIANCE` | `RECOMMENDED`), `ched_errata_notes` (CHED-side template typos for respectful cover-letter errata), and `created_by`.
- **Atomic CAPA Findings (`capa_findings`):**
  - Tracks `evaluation_id`, `application_id`, `finding_code` (`F-01`..`F-NN`), `instrument_part` (`PART_I` | `PART_II`), `page_citation`, `instrument_row_ref`, `rqat_remark`, `atomic_deliverable`, `lead_pic_user_id`, `joint_pic_user_id`, `target_date`, `draft_status` (`PENDING` | `DONE`), `signed_status` (`PENDING` | `DONE`), `gdrive_status` (`PENDING` | `DONE`), `directive_ref` (`ACTS-YYYY-LTR-NNN`), `staged_file_path`, `gdrive_url`, `viewer_access_verified`, `mock_status` (`PENDING` | `COMPLIED` | `NOT_COMPLIED`), and `mock_remarks`.

### 2. Per-Person Granular PIC Directive & Checklist Generator (Story 7.2)
- Generates per-PIC **Compliance Directives** (`ACTS-YYYY-LTR-NNN`) and **Attachment A Granular Checklists** (`ACTS-QA-FM-002` structure) filtered by `lead_pic_user_id` or `joint_pic_user_id`.
- Tracks `Draft -> Signed -> GDrive` lifecycle per `finding_code` (`F-01`..`F-NN`) with validation preventing `GDrive` completion before `Signed` and `Signed` before `Draft`.
- Surfaces overdue items (`target_date < today` and not all 3 stages `DONE`) and PIC bottlenecks on the `/capa` dashboard.

### 3. Canonical Repository Staging, Link Health & Pre-Filled Evaluation Exporter (Story 7.3)
- **Staging & Link Health Scanner (`evaluateStagingHygiene`):**
  - Checks every finding's `staged_file_path` (exists, `filesize > 0`, passes `HygieneScannerService::scanFile` / `assertValidPdf` when `.pdf`), checks `gdrive_url` (valid `https://` URL and `viewer_access_verified = 1`), and flags empty canonical folders (`staged_folders` or missing deliverables).
- **Resubmission Packet & Pre-Filled Instrument Exporter:**
  - Generates HTML/JSON/CSV outputs for:
    1. **Formal Compliance Cover Letter** (includes `ched_reference_no`, respectful `ched_errata_notes`, and OR attachment references).
    2. **Fresh Omnibus Affidavit** attestation summary.
    3. **Document Access Directory** (`finding_code`, `instrument_row_ref`, `gdrive_url`, `viewer_access_verified`).
    4. **Pre-Filled CHED Evaluation Instrument `"DOCUMENTS REQUIRED"` Table** binding verified URLs directly to Part I & Part II rows.

### 4. Mock RQAT Walkthrough Mode & Directory Hardening Report / Gate C (Story 7.4)
- **Mock Walkthrough Scorecard (`capa_findings` + `gate_c_hardening_reports`):**
  - Allows Co-Chair / VPAA / Auditors to mark each finding `COMPLIED` or `NOT_COMPLIED` with `mock_remarks` across `PART_I` and `PART_II`.
- **Gate C Hardening Report (`gate_c_hardening_reports`):**
  - Persists `application_id`, `evaluation_id`, `zero_byte_check_passed`, `viewer_access_passed`, `zero_external_metadata_passed`, `mock_blockers_count`, `signed_by_user_id`, `signed_at`, and `status` (`BLOCKED` | `SIGNED_READY`).
  - **Hard Export Gate:** `exportResubmissionPacket()` throws `RuntimeException('GATE_C_BLOCKED: ...')` if any finding has `mock_status !== 'COMPLIED'`, any staging hygiene failure exists, or Gate C is not `SIGNED_READY`.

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
├── sql/migrations/008_epic7_capa_resubmission.sql
├── src/Domain/
│   └── CapaResubmissionService.php
├── src/Http/
│   └── CapaController.php
└── tests/Integration/
    ├── CapaResubmissionTest.php
    └── CapaHttpTest.php
```

---

## Code Style & Testing Strategy

- Strict types (`declare(strict_types=1);`), prepared statements only, zero `@` suppression, zero external dependencies, strict CSP (`default-src 'self'`), zero forbidden terminology.
- Tests cover:
  - `CapaResubmissionTest`: Evaluation ingestion + atomic decomposition with Part I/II citations & errata notes, PIC directive `ACTS-YYYY-LTR-NNN` + `Draft -> Signed -> GDrive` lifecycle & overdue detection, staging hygiene (0-byte file, missing `viewer_access_verified`, empty folder), pre-filled Evaluation Tool link binding, and Gate C blocking export when mock blockers or hygiene failures exist.
  - `CapaHttpTest`: authenticated `/capa*` GET/POST routes, RBAC, and CSRF enforcement.

---

## Boundaries

- **Always do:** Run `check-fast.ps1` and `tests/run.php` after every slice; enforce RBAC + CSRF on all POST routes; keep `finding_count: 0`.
- **Ask first:** Modifying Epic 1–6 or Epic 8 tables, or adding external dependencies.
- **Never do:** Suppress errors with `@`, use `mail()`, bypass CSRF/RBAC, or leak forbidden terminology.

---

## Success Criteria

1. Migration `008_epic7_capa_resubmission.sql` applies cleanly on `dev` and `test`.
2. Evaluation findings ingest with `ched_reference_no`, `Part I`/`Part II` page citations, errata notes, and split into atomic `F-01`..`F-NN` deliverables with Lead + Joint PICs and target dates.
3. Per-person directives (`ACTS-YYYY-LTR-NNN`) and Attachment A checklists track `Draft -> Signed -> GDrive` and flag overdue/bottleneck items.
4. Staging hygiene scanner flags 0-byte/missing/unverified-viewer items, and pre-filled exporter generates Cover Letter (with errata), Omnibus Affidavit summary, Document Access Directory, and `"DOCUMENTS REQUIRED"` URL bindings.
5. Mock Walkthrough scorecard and signed Gate C Hardening Report block final resubmission packet export whenever any blocker or hygiene error remains open.
6. `check-fast.ps1` (`finding_count: 0`) and all `tests/run.php` tests pass.

---

## Out of Scope (Deferred)

- Live Google Drive OAuth API polling or external PDF rendering outside existing `ArtifactVaultService` / Office COM exporter (deferred to V2).

---

## Open Questions

None — all requirements trace directly to `Epic 7` (`RQAT-7`, Stories 7.1–7.4).
