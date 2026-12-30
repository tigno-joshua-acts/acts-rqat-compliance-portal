# Task List: ACTS RQAT Compliance Portal — Module 3 (`epic-5-artifact-vault-hygiene`)

Source plan: `c:\2026RQAT\portal\tasks\plan.md` | Source spec: `c:\2026RQAT\portal\spec\SPEC-epic-5-artifact-vault-hygiene.md`

---

## Phase 1: Schema, Hygiene Scanner & Vault Core (`RQAT-25`–`RQAT-28`)

### Task 1: Migration `003_epic5_artifact_vault.sql`, gitignored `storage/`, and `HygieneScannerService` (`RQAT-27`)

**Description:** Create `003_epic5_artifact_vault.sql` (`artifacts`, `artifact_revisions`), ignore `storage/` in `portal/.gitignore`, and implement `HygieneScannerService` invoking `rqat_engine.py audit` / `sanitize` and validating `%PDF-` + `> 0`-byte PDF files.

**Acceptance criteria:**
- [x] `migrate.php --env=test` applies `003_epic5_artifact_vault.sql` idempotently with zero checksum drift.
- [x] `HygieneScannerService::scanFile()` blocks forbidden tokens (`HYGIENE_BLOCKED`) while passing clean English text (`advisory`, `comparison`, `provision`).
- [x] `HygieneScannerService::assertValidPdf()` rejects 0-byte or non-`%PDF-` files.

**Verification:**
- [x] Tests pass: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php --filter HygieneScannerTest`
- [x] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`

**Dependencies:** Epic 2 (`7cf1998`)

**Files likely touched:**
- `portal/.gitignore`
- `portal/sql/migrations/003_epic5_artifact_vault.sql`
- `portal/src/Domain/HygieneScannerService.php`
- `portal/tests/Integration/HygieneScannerTest.php`
- `portal/tests/run.php`

**Estimated scope:** Medium (5 files)

---

### Task 2: `ArtifactVaultService` (3-Class Registry, `FM-001`/`FM-002` `.docx` gen, PDF lock, `OBSOLETE` archiving) (`RQAT-25`, `RQAT-26`, `RQAT-28`)

**Description:** Implement `ArtifactVaultService` covering `LST-001`–`LST-003` artifact registration with strict doc-code regex validation, Option-A `FM-001`/`FM-002` `.docx` generation via `rqat_engine.py sanitize` (enforcing `sign_off_date <= effective_date`), upload scanning, Read-Only PDF release locking, atomic `OBSOLETE` archiving of superseded revisions, and filtered `listActiveSubmissionArtifacts()`.

**Acceptance criteria:**
- [x] Enforces `ACTS-[UNIT]-[DOCTYPE]-[NNN]` for `maintained_doc` (`LST-001`) and `ACTS-YYYY-LTR/MEM/MOA-NNN` for `executed_legal_instrument` (`LST-002`), while accepting `immutable_primary_record` (`LST-003`).
- [x] Generates clean `FM-001`/`FM-002` `.docx` files and rejects `sign_off_date > effective_date`.
- [x] Blocks `releasePdf()` for `HYGIENE_BLOCKED` revisions, marks prior `RELEASED_PDF` revisions `OBSOLETE`, and excludes `DRAFT`/`HYGIENE_BLOCKED`/`OBSOLETE` from `listActiveSubmissionArtifacts()`.

**Verification:**
- [x] Tests pass: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php --filter ArtifactVaultHygieneTest`
- [x] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`

**Dependencies:** Task 1

**Files likely touched:**
- `portal/src/Domain/ArtifactVaultService.php`
- `portal/tests/Integration/ArtifactVaultHygieneTest.php`
- `portal/tests/run.php`

**Estimated scope:** Small (3 files)

---

### Checkpoint: After Tasks 1–2 (Vault Core & Hygiene Gate)
- [x] `check-fast.ps1` passes with `0` findings
- [x] `migrate.php --env=test`, `HygieneScannerTest`, and `ArtifactVaultHygieneTest` pass

---

## Phase 2: Vault Web UI & Live E2E (`RQAT-25`–`RQAT-28`)

### Task 3: `VaultController` (`/vault` SSR UI), `VaultHttpTest`, and `actscolleges_rqat_dev` migration (`RQAT-25`–`RQAT-28`)

**Description:** Implement `VaultController` serving `/vault` (Master Lists `LST-001`–`LST-003`, `FM-001`/`FM-002` `.docx` generator form, file upload + hygiene status, and step-up PDF release lock), wire routes into `public/index.php` and `LayoutView`, add `VaultHttpTest`, and migrate `actscolleges_rqat_dev`.

**Acceptance criteria:**
- [ ] `/vault` renders under `CSP: default-src 'self'` with CSRF, role guards (`MOCK_EVALUATOR_READONLY` -> `403`), and 5-min step-up on PDF release.
- [ ] Live HTTP E2E verifies registering an artifact, generating an `FM-001` `.docx`, blocking a forbidden-token upload, and releasing a Read-Only PDF.
- [ ] `check-fast.ps1`, `migrate.php --env=dev`, and full `tests/run.php` pass with `0` failures.

**Verification:**
- [ ] Full suite: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php`
- [ ] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`

**Dependencies:** Task 2

**Files likely touched:**
- `portal/src/Http/VaultController.php`
- `portal/src/Http/LayoutView.php`
- `portal/public/index.php`
- `portal/tests/Integration/VaultHttpTest.php`
- `portal/tests/run.php`

**Estimated scope:** Medium (5 files)

---

### Checkpoint: After Task 3 (Module 3 Complete & Verified)
- [ ] `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php` passes 100% of Module 1–3 tests
- [ ] `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1` passes with `0` findings
- [ ] `CONSTRAINTS.md` Measured ratchet updated with Module 3 baseline test and assertion counts
