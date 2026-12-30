# Implementation Plan: ACTS RQAT Compliance Portal — Module 3 (`epic-5-artifact-vault-hygiene`)

Source spec: `c:\2026RQAT\portal\spec\SPEC-epic-5-artifact-vault-hygiene.md` | Quality contract: `c:\2026RQAT\portal\CONSTRAINTS.md` | Jira Epic: `RQAT-5` (`RQAT-25`–`RQAT-28`)

---

## Overview

Module 3 (`epic-5-artifact-vault-hygiene`) delivers the **3-Class Artifact Vault & Silent-QA Hygiene Gate** on top of Module 1's auth/RBAC/application spine. It adds `003_epic5_artifact_vault.sql`, `HygieneScannerService` (reusing `rqat_engine.py` `audit`/`sanitize` and validating `%PDF-` headers), `ArtifactVaultService` (`LST-001`–`LST-003` Master Lists, `FM-001`/`FM-002` `.docx` generation, `HYGIENE_BLOCKED` gating, Read-Only PDF locking, and atomic `OBSOLETE` archiving), and `VaultController` SSR UI under `CSP: default-src 'self'`.

---

## Dependency Graph & Architecture Decisions

```text
Task 1: Migration 003 + storage/ .gitignore + HygieneScannerService (RQAT-27)
  │
  ▼
Task 2: ArtifactVaultService — 3-Class Registry, FM-001/002 Gen, PDF Lock & OBSOLETE (RQAT-25, 26, 28)
  │
  ▼
Task 3: VaultController (/vault SSR UI) + Live HTTP E2E & Dev Migration (RQAT-25–RQAT-28)
```

### Key Architecture Decisions
- **Single Hygiene Source of Truth:** `HygieneScannerService` invokes `c:\2026RQAT\.agents\skills\rqat-artifact-and-audit-engine\scripts\rqat_engine.py` via `proc_open` so forbidden tokens and Option-A `.docx` sanitization never drift between CLI and portal.
- **Randomized Disk Filenames Outside Webroot:** Vault files live in gitignored `portal/storage/vault/` using `bin2hex(random_bytes(16))` filenames so user-supplied filenames or codes cannot traverse directories.
- **Atomic PDF Release & `OBSOLETE` Archiving:** `releasePdf()` runs inside a DB transaction, rejecting any revision that is not `HYGIENE_PASSED` or lacks a valid `%PDF-` non-zero file, then marks prior `RELEASED_PDF` revisions of the same artifact `OBSOLETE`.

---

## Task List

### Phase 1: Schema, Hygiene Scanner & Vault Core (`RQAT-25`–`RQAT-28`)
- [x] Task 1: Migration `003_epic5_artifact_vault.sql`, gitignored `storage/`, and `HygieneScannerService` (`RQAT-27`)
- [ ] Task 2: `ArtifactVaultService` (3-Class Registry, `FM-001`/`FM-002` `.docx` gen, PDF lock, `OBSOLETE` archiving) (`RQAT-25`, `RQAT-26`, `RQAT-28`)

### Checkpoint: Vault Core & Hygiene Gate
- [ ] `check-fast.ps1`, `migrate.php --env=test`, `HygieneScannerTest`, and `ArtifactVaultHygieneTest` pass

### Phase 2: Vault Web UI & Live E2E (`RQAT-25`–`RQAT-28`)
- [ ] Task 3: `VaultController` (`/vault` SSR UI), `VaultHttpTest`, and `actscolleges_rqat_dev` migration (`RQAT-25`–`RQAT-28`)

### Checkpoint: Complete (Module 3)
- [ ] `check-fast.ps1` (`0` hygiene findings), `migrate.php --env=test`, and full `tests/run.php` suite pass 100%, with `CONSTRAINTS.md` ratchet updated

---

## Risks and Mitigations

| Risk | Impact | Mitigation |
|---|---|---|
| Path traversal via uploaded filename or `doc_code` | High | Store files under `storage/vault/` with random hex names; validate `doc_code` with strict regex |
| `HYGIENE_BLOCKED` or 0-byte PDF promoted to `RELEASED_PDF` | High | Enforce `HYGIENE_PASSED` + `%PDF-` + `filesize > 0` inside `ArtifactVaultService::releasePdf()` |
| `OBSOLETE` revisions appearing in CHED index | High | Filter `listActiveSubmissionArtifacts()` strictly on `r.status = 'RELEASED_PDF'` |

## Open Questions

None.
