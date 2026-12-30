# Spec: `epic-10-existing-findings-seeder` (ACTS RQAT Compliance Portal — V1)

- **Module ID:** `epic-10-existing-findings-seeder`
- **Jira Epic:** `RQAT-48` (Stories 10.1–10.4 / `RQAT-50`–`RQAT-53`)
- **Depends On:** `epic-1-governance-auth`, `epic-2-ched-instrument`, `epic-7-capa-resubmission`
- **Governing Basis:** `MORPHE (CMO No. 40, s. 2008)`, `CMO No. 25, s. 2015`, `CMO No. 02, s. 2014`, and ACTS Colleges December 10, 2026 CHED-NCR Initial Permit (`AY 2027-2028`) Evaluation Instruments (`BSCS`, `BSEMC`, `BSIS`) + Per-Person Checklists (`ACTS-2026-LTR-001`..`012`).

---

## Assumptions

ASSUMPTIONS I'M MAKING:
1. **Curated JSON Fixture Over Runtime PDF Parsing:** Rather than shipping a heavyweight runtime PDF parser in PHP, we extract the real `BSCS`, `BSEMC`, and `BSIS` evaluation metadata, Drive folder links, Part I/II `Not Complied` / `Complied` findings, and `ACTS-2026-LTR-001`..`012` PIC mappings into a clean, version-controlled JSON fixture (`portal/scripts/fixtures/existing_rqat_seed.json`) audited with `rqat_engine.py audit` (`finding_count: 0`).
2. **Lead-Sibling Structure:** `BSCS` is seeded as the Lead `IICT` application (`lead_application_id = NULL`), while `BSEMC` and `BSIS` link to `BSCS` (`lead_application_id = <BSCS_ID>`), matching the `"Please refer to BSCS tool"` Part I inheritance in the raw PDFs.
3. **Non-Destructive Idempotency:** Re-running the seeder inserts missing applications, evaluations, instrument responses, and CAPA findings (`ON DUPLICATE KEY UPDATE` / `INSERT IGNORE` on natural keys) without overwriting user-updated `COMPLIED`, `SIGNED`, `GDRIVE`, or `mock_status` progress.
-> Correct me now or I'll proceed with these.

---

## Objective

Pre-populate the ACTS RQAT Compliance Portal (`dev` and `test` environments) with ACTS Colleges' real December 10, 2026 Initial Permit evaluation baseline so that on first login, `/applications`, `/instrument`, and `/capa` immediately display:
1. **Active Program Applications (Story 10.1):** `BSCS` (`CMO No. 25, s. 2015`, Lead), `BSEMC` (`CMO No. 02, s. 2014`, Sibling), and `BSIS` (`CMO No. 25, s. 2015`, Sibling) for `AY 2027-2028`.
2. **Existing CHED-NCR Evaluation Findings & Instrument Links (Story 10.2):** `rqat_evaluations` records (`2026-12-10` inspection date) and `capa_findings` (`F-01`..`F-NN`) with exact `Part I`/`Part II` page citations, CHED remarks, and Google Drive links from the 3 raw PDFs, plus Part I/II `instrument_responses` baseline statuses.
3. **Per-Person PIC Checklist Mappings (Story 10.3):** Every seeded CAPA finding linked to its Lead PIC (`PIC-01`..`PIC-12` -> `officers.officer_id`) and `ACTS-2026-LTR-NNN` directive reference.
4. **Idempotent Seeder & Verification (Story 10.4):** A clean PHP service (`ExistingFindingsSeeder`) wired into `scripts/seed_existing_findings.php` and `scripts/seed.php` with automated tests proving zero duplicates on repeat runs and `finding_count: 0`.

---

## Tech Stack & Commands

- **Backend:** Native PHP `8.2.12` (`declare(strict_types=1);`, PDO `mysql`, `ATTR_EMULATE_PREPARES => false`).
- **Database:** MySQL 8.0 / MariaDB 10.4+ (`actscolleges_rqat_{dev,test,tst,prod}`, `utf8mb4_unicode_ci`).
- **Commands:**
  - Seed Dev (base + existing findings): `php c:\2026RQAT\portal\scripts\seed.php --env=dev`
  - Fast Check: `powershell -NoProfile -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
  - Full Test Suite: `php c:\2026RQAT\portal\tests\run.php`

---

## Project Structure (Additions)

```
portal/
├── scripts/
│   ├── fixtures/existing_rqat_seed.json
│   └── seed.php                         (calls ExistingFindingsSeeder::seedFromJson)
├── src/Domain/
│   └── ExistingFindingsSeeder.php
└── tests/Integration/
    └── ExistingFindingsSeederTest.php
```

---

## Code Style & Testing Strategy

- Strict types (`declare(strict_types=1);`), prepared statements only, zero `@` suppression, zero external dependencies, zero forbidden terminology.
- Tests cover:
  - `ExistingFindingsSeederTest`: Seeds `BSCS` (Lead), `BSEMC` (Sibling), and `BSIS` (Sibling), verifies `rqat_evaluations`, `capa_findings` with `Part I`/`Part II` citations & `ACTS-2026-LTR-NNN` PIC mappings, verifies user-updated status preservation on repeat run, and asserts identical row counts on idempotent re-run.

---

## Boundaries

- **Always do:** Run `check-fast.ps1` and `tests/run.php` after every slice; keep `finding_count: 0`; never modify files outside `c:\2026RQAT\portal\`.
- **Ask first:** Modifying schema tables or adding new migrations (Epic 10 reuses existing Epic 1, 2, and 7 tables).
- **Never do:** Overwrite user-remediated CAPA statuses on repeat seed runs, use `@` suppression, or leak forbidden terminology.

---

## Success Criteria

1. `BSCS` (Lead), `BSEMC` (Sibling), and `BSIS` (Sibling) applications seed cleanly under `IICT`.
2. `rqat_evaluations`, `capa_findings`, and `instrument_responses` contain real extracted findings, Part I/II citations, Drive URLs, and `ACTS-2026-LTR-NNN` PIC assignments.
3. Re-running `Seeder::seed()` / `ExistingFindingsSeeder::seedFromJson()` produces zero duplicate rows and preserves existing user edits.
4. `check-fast.ps1` (`finding_count: 0`) and `tests/run.php` pass 100%.

---

## Out of Scope (Deferred)

- Automated binary PDF text extraction inside PHP at runtime (handled via curated, audited JSON fixture).
- Guided Step-by-Step UX & Plain-English UI updates (covered in Sprint 3 / Epic 11 `RQAT-49`).

---

## Open Questions

None — all requirements trace directly to `Epic 10` (`RQAT-48`, Stories 10.1–10.4).
