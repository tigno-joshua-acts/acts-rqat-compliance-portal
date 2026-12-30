# Spec: `epic-5-artifact-vault-hygiene` (ACTS RQAT Compliance Portal — V1)

- **Module ID:** `epic-5-artifact-vault-hygiene` ([capability-map.md](file:///c:/2026RQAT/portal/spec/capability-map.md))
- **Jira Epic:** `RQAT-5` (`RQAT-25`, `RQAT-26`, `RQAT-27`, `RQAT-28`)
- **Depends On:** `epic-1-governance-auth` (`RQAT-1`, shipped)
- **Governing Basis:** CHED MORPHE (`CMO No. 40, s. 2008`), Institutional Quality Assurance (`CMO No. 46, s. 2012 / IQAA`), and [review_state_machine.json](file:///c:/2026RQAT/.agents/skills/silent-qa-committee-lifecycle/references/review_state_machine.json).

---

## Assumptions

ASSUMPTIONS I'M MAKING:
1. **Reuse Canonical Python Hygiene & Template Engine:** Rather than re-implementing OOXML/PDF parsing from scratch, PHP invokes the existing `rqat_engine.py` CLI (`audit` and `sanitize`) and `export_pdf.ps1` (with pure-PHP `%PDF-` header & `> 0`-byte validation) stored under `c:\2026RQAT\.agents\skills\rqat-artifact-and-audit-engine\scripts\`, keeping one single source of truth for forbidden tokens and Option-A sanitization.
2. **Local Portal Vault Storage:** Uploaded and generated compliance files are stored inside an untracked `portal/storage/vault/` directory (with `storage/` gitignored) using randomized internal filenames on disk so user-supplied filenames never traverse paths or collide; metadata and Master Lists (`LST-001`–`LST-003`) live in MySQL (`actscolleges_rqat_*`).
3. **5-Gate Routing Boundary:** Epic 5 owns the 3-Class Artifact Registry, `FM-001`/`FM-002` `.docx` generation, automated hygiene gate, Read-Only PDF lock, and `OBSOLETE` archiving. Multi-gate committee transitions (`Gate 1`–`Gate 5`) and dual-hat cross-routing (`RQAT-29`–`RQAT-32`) belong to Epic 6 (`epic-6-committee-workflow`) and call Epic 5's `ArtifactVaultService` APIs.
4. **Pure-PHP Fallback in Sandbox/CI:** Where Microsoft Word COM is unavailable (e.g., headless CI or sandboxed tests), PDF release registration validates `%PDF-` magic bytes and `> 0` byte size on supplied or generated PDFs while `export_pdf.ps1` handles live Word COM export on Windows hosts.
-> Correct me now or I'll proceed with these.

---

## Objective

Provide a controlled, audit-clean **3-Class Artifact Vault & Silent-QA Hygiene Gate** inside the **ACTS RQAT Compliance Portal** so that:
1. Every uploaded or authored compliance artifact is classified (`maintained_doc`, `executed_legal_instrument`, `immutable_primary_record`) and indexed into Master Lists (`LST-001`, `LST-002`, `LST-003`) with strict document coding (`ACTS-[UNIT]-[DOCTYPE]-[NNN]` or `ACTS-YYYY-LTR/MEM-NNN`) (`RQAT-25`).
2. `FM-002` correspondence and `FM-001` controlled `.docx` deliverables are generated cleanly from official ACTS templates with institutional metadata, sign-off date checks (`<= Effective Date`), and zero placeholder/guide-box leaks (`RQAT-26`).
3. Every uploaded or generated `.docx`, `.xlsx`, and `.pdf` passes the automated **Zero-ISO, Metadata & Placeholder Hygiene Scanner** (`SILENT_QA_ISO_LEAK == 0`, `METADATA_HYGIENE == 0`) before advancing (`RQAT-27`).
4. Approved deliverables are locked as Read-Only PDFs (`%PDF-`, `> 0` bytes) while superseded revisions are automatically marked `OBSOLETE` and excluded from active CHED submission indexes (`RQAT-28`).

---

## Scope & Functional Requirements

### 1. 3-Class Artifact Registry & Master Lists (`RQAT-25`)
- **Artifact Classes (`artifacts` table):**
  - `maintained_doc` (`LST-001`): Requires document code matching `^ACTS-[A-Z]{2,6}-[A-Z]{2,5}-\d{3}$` (e.g., `ACTS-IICT-MAN-001`), two-digit revision number (`00`, incrementing per release), effective date, and permanent `GP/GR Compliance File` retention.
  - `executed_legal_instrument` (`LST-002`): Requires correspondence/instrument code matching `^ACTS-\d{4}-(LTR|MEM|MOA)-\d{3}$` (or legal reference), counterparty, notarization/execution date, expiry date, and retention schedule.
  - `immutable_primary_record` (`LST-003`): Third-party primary records (`SEC`, `LGU`, `TOR`, `PRC`, `OR`) stored untouched without institutional headers/footers and indexed under `LST-003` with operational retention rules.
- **Versioned Revisions (`artifact_revisions`):** Tracks `revision_no`, `status` (`DRAFT`, `HYGIENE_BLOCKED`, `HYGIENE_PASSED`, `RELEASED_PDF`, `OBSOLETE`), `file_path`, `sha256_hash`, `file_size_bytes`, `pdf_path`, `pdf_sha256`, `hygiene_report_json`, and `created_by_officer_id`.

### 2. Official `FM-002` Letterhead & `FM-001` Controlled `.docx` Generator (`RQAT-26`)
- **Structured Form -> Option-A `.docx` Generation:**
  - Uses [rqat_engine.py](file:///c:/2026RQAT/.agents/skills/rqat-artifact-and-audit-engine/scripts/rqat_engine.py) `sanitize` against official templates in `c:\2026RQAT\Document Templates\` (`FM-001` Letter/Folio × Portrait/Landscape and `FM-002` Letter/Folio).
  - Enforces sign-off date `<= effective_date` before generation.
  - Strips instructional guide boxes, blank pages, `BED`/`TVET` cross-references on `COL` outputs, and placeholder telephone tokens, setting clean institutional `ACTS Colleges` creator metadata.

### 3. Automated Zero-ISO, Metadata & Placeholder Hygiene Scanner (`RQAT-27`)
- **Mandatory Scan on Upload & Generation:**
  - Runs `rqat_engine.py audit --path <file>` on every `.docx`, `.xlsx`, `.pdf`, or text artifact entering `artifact_revisions`.
  - Records structured findings in `hygiene_report_json` and sets revision status to `HYGIENE_BLOCKED` whenever `finding_count > 0` (`SILENT_QA_ISO_LEAK`, `METADATA_HYGIENE`, `AUDIT-ZERO-BYTE`).
  - Blocks `RELEASED_PDF` promotion while `HYGIENE_BLOCKED` or unscanned.

### 4. Read-Only PDF Locking & Automatic `OBSOLETE` Archiving (`RQAT-28`)
- **PDF Release Gate:**
  - Validates `%PDF-` header bytes and `> 0` file size on the target PDF (produced via `export_pdf.ps1` or uploaded/supplied Read-Only PDF for `immutable_primary_record`).
  - Promotes the new revision to `RELEASED_PDF` and atomically transitions any prior `RELEASED_PDF` revision of the same `artifact_id` to `OBSOLETE` (`archived_at = NOW()`).
- **CHED Submission Index Filtering:**
  - `listActiveSubmissionArtifacts(?int $applicationId)` returns **only** `RELEASED_PDF` revisions, strictly excluding `DRAFT`, `HYGIENE_BLOCKED`, and `OBSOLETE` revisions.

---

## Tech Stack

- **Backend:** Native PHP `8.2.12` (`declare(strict_types=1);`, PDO `mysql`, `ATTR_EMULATE_PREPARES => false`, `proc_open` to Python 3.15 `rqat_engine.py`).
- **Database:** MySQL 8.0 / MariaDB 10.4+ (`actscolleges_rqat_{dev,test,tst,prod}`, `utf8mb4_unicode_ci`).
- **Frontend:** Server-rendered PHP templates (`LayoutView`) under `CSP: default-src 'self'`.

---

## Commands

```powershell
# Fast syntax + floor + per-file zero-ISO hygiene check (< 5s)
powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1

# Apply idempotent migrations (including 003_epic5_artifact_vault.sql)
D:\xampp\php\php.exe c:\2026RQAT\portal\scripts\migrate.php --env=test

# Run full test suite against actscolleges_rqat_test
D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php
```

---

## Project Structure (Epic 5 Additions)

```text
c:\2026RQAT\portal\
├── storage/vault/                     # Gitignored runtime vault storage (.docx, .xlsx, .pdf)
├── sql/migrations/
│   └── 003_epic5_artifact_vault.sql   # artifacts, artifact_revisions
├── src/
│   ├── Domain/
│   │   ├── HygieneScannerService.php  # Invokes rqat_engine.py audit/sanitize + %PDF- validation
│   │   └── ArtifactVaultService.php   # 3-class registry, LST-001..003, FM-001/002 gen, PDF lock, OBSOLETE
│   └── Http/
│       └── VaultController.php        # /vault, /vault/generate, /vault/upload, /vault/release SSR UI
└── tests/Integration/
    ├── ArtifactVaultHygieneTest.php   # Unit/integration tests for RQAT-25..28
    └── VaultHttpTest.php              # Live HTTP E2E for /vault routes & RBAC
```

---

## Code Style

```php
<?php
declare(strict_types=1);

namespace App\Domain;

use RuntimeException;

final class HygieneScannerService
{
    public function assertValidPdf(string $pdfPath): int
    {
        $size = is_file($pdfPath) ? filesize($pdfPath) : false;
        $fh = is_file($pdfPath) ? fopen($pdfPath, 'rb') : false;
        $magic = $fh !== false ? fread($fh, 5) : '';
        if ($fh !== false) {
            fclose($fh);
        }
        if ($size === false || $size <= 0 || $magic !== '%PDF-') {
            throw new RuntimeException('Invalid or 0-byte PDF file.', 422);
        }
        return $size;
    }
}
```

---

## Testing Strategy

- **Automated Integration & Abuse-Case Suite (`tests/run.php`):**
  - Verifies `LST-001` (`maintained_doc`), `LST-002` (`executed_legal_instrument`), and `LST-003` (`immutable_primary_record`) code validation and retention defaults.
  - Verifies `FM-001`/`FM-002` `.docx` generation via `rqat_engine.py sanitize` rejects sign-off date `> effective_date` and produces an audit-clean `.docx`.
  - Verifies `HygieneScannerService` blocks a deliberate forbidden-token file (`HYGIENE_BLOCKED`) and prevents promoting it to `RELEASED_PDF`, while passing clean English text (`advisory`, `comparison`, `provision`).
  - Verifies Read-Only PDF lock validates `%PDF-` + `> 0` bytes, atomically marks prior revisions `OBSOLETE`, and excludes `DRAFT`/`OBSOLETE` from `listActiveSubmissionArtifacts()`.
  - Verifies `/vault` HTTP CSRF, `MOCK_EVALUATOR_READONLY` `403` on mutations, and step-up protection on PDF release.

---

## Boundaries

- **Always do:** Enforce `declare(strict_types=1);`, PDO prepared statements, `HttpGuard::requireCsrf` + `HttpGuard::requireRole`, `check-fast.ps1`, and zero-ISO hygiene (`finding_count: 0`).
- **Ask first:** Modifying `Document Templates/` or `forbidden_tokens.json`, or adding external Composer/npm packages.
- **Never do:** Store vault files inside `public/` webroot, allow `HYGIENE_BLOCKED` or 0-byte PDFs into `RELEASED_PDF`, or expose `OBSOLETE` revisions in active CHED indexes.

---

## Success Criteria

1. `003_epic5_artifact_vault.sql` applies cleanly and idempotently on `actscolleges_rqat_test` and `actscolleges_rqat_dev`.
2. All 4 stories (`RQAT-25`, `RQAT-26`, `RQAT-27`, `RQAT-28`) pass automated integration and HTTP tests in `tests/run.php`.
3. `check-fast.ps1` (including per-file `rqat_engine.py audit`) exits `0` with `finding_count: 0`.

---

## Out of Scope (Deferred)

- 5-Gate Committee Review state machine, 4-rule Dual-Hat Anti-Self-Review cross-router, and BOT ratification batching (`RQAT-6` / `epic-6-committee-workflow`).
- Post-RQAT CAPA finding ingestion & Drive staging link health checks (`RQAT-7` / `epic-7-capa-resubmission`).

---

## Open Questions

None — all Epic 5 rules are defined by [review_state_machine.json](file:///c:/2026RQAT/.agents/skills/silent-qa-committee-lifecycle/references/review_state_machine.json) and `rqat_engine.py`.
