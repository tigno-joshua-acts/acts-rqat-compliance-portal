# Implementation Plan: ACTS RQAT Compliance Portal — Module 2 (`epic-2-ched-instrument`)

Source spec: `c:\2026RQAT\portal\spec\SPEC-epic-2-ched-instrument.md` | Quality contract: `c:\2026RQAT\portal\CONSTRAINTS.md` | Jira Epic: `RQAT-2` (`RQAT-13`–`RQAT-16`)

---

## Overview

Module 2 (`epic-2-ched-instrument`) implements the row-by-row **CHED Evaluation Instrument (`Part I` + `Part II`)** engine on top of Module 1's auth, RBAC, roster, and application intake spine. It adds database-backed extensible PSG catalog management (`7` pre-loaded PSGs + custom PSGs), auto-generation of the `10` Part I and `12` Part II sections mapped to `PIC-01`..`PIC-12`, 1-level Lead-vs.-Sibling Part I inheritance, the `7` Non-Negotiable Statutory Blockers (`SB-01`..`SB-07`) with `STATUTORY_BLOCKER`/`CMO_DEFICIENCY`/`QA_ADVISORY` separation, supplemental SAS & Practicum overlays, and server-rendered UI under `CSP: default-src 'self'`.

---

## Dependency Graph & Architecture Decisions

```text
Task 1: Migration 002 + PsgCatalogService (7 PSGs + Custom PSG CRUD)
  │
  ▼
Task 2: InstrumentEngineService — Part I/II Generation, PIC Mapping & Lead/Sibling Inheritance (RQAT-13, RQAT-14)
  │
  ▼
Task 3: InstrumentEngineService — SB-01..07 Blockers, Severity Split & SAS/Practicum Overlays (RQAT-15, RQAT-16)
  │
  ▼
Task 4: InstrumentController (/instrument, /psg-catalog SSR UI) + Live HTTP E2E & Dev Seed (RQAT-13–RQAT-16)
```

### Key Architecture Decisions
- **Seed Directly from Canonical JSONs:** `002_epic2_ched_instrument.sql` + `PsgCatalogService` / `InstrumentEngineService` load section definitions, `SB-01`..`SB-07`, and the `7` PSGs from `ched_instrument_schema.json` and `psg_catalog.json` rather than hardcoding duplicate arrays.
- **1-Level Lead-vs.-Sibling Inheritance:** Sibling applications (`lead_application_id IS NOT NULL`) reference a single Lead application's Part I rows (`"Please refer to <Lead> tool"`); self-referencing and 2-hop sibling chains are rejected at the domain boundary.
- **Epic 1 Permit Sync:** `SB-01` (`SEC`), `SB-02` (`TCT_OR_LEASE`), and `SB-03` (`LGU_EDUC_OCCUPANCY`) derive live state from Epic 1 `institution_profile` and `statutory_permits` so provisional or expired permits automatically block Gate 4 readiness.

---

## Task List

### Phase 1: Schema, PSG Catalog & Instrument Core (`RQAT-13`, `RQAT-14`)
- [x] Task 1: Migration `002_epic2_ched_instrument.sql` and extensible `PsgCatalogService` (`RQAT-14`)
- [x] Task 2: Part I/II row generator, `PIC-01`..`PIC-12` mapping, and Lead-vs.-Sibling inheritance (`RQAT-13`, `RQAT-14`)

### Checkpoint: Schema, Catalog & Inheritance
- [x] `check-fast.ps1`, `migrate.php --env=test`, `PsgCatalogTest`, and `InstrumentPartInheritanceTest` pass

### Phase 2: Statutory Blockers, Overlays & Web UI (`RQAT-15`, `RQAT-16`)
- [ ] Task 3: `SB-01`..`SB-07` blockers, `STATUTORY_BLOCKER`/`CMO_DEFICIENCY`/`QA_ADVISORY` split, and SAS/Practicum overlays (`RQAT-15`, `RQAT-16`)
- [ ] Task 4: `InstrumentController` (`/instrument`, `/psg-catalog` SSR UI), live HTTP E2E tests, and `actscolleges_rqat_dev` seed (`RQAT-13`–`RQAT-16`)

### Checkpoint: Complete (Module 2)
- [ ] `check-fast.ps1` (`0` hygiene findings), `migrate.php --env=test`, and full `tests/run.php` suite pass 100%, with `CONSTRAINTS.md` ratchet updated

---

## Risks and Mitigations

| Risk | Impact | Mitigation |
|---|---|---|
| 2-hop or circular `lead_application_id` inheritance | High | Enforce 1-level Lead -> Sibling constraint in `InstrumentEngineService::assignLead()` and test abuse cases |
| Provisional LGU occupancy permit bypassed via manual blocker toggle | High | Derive `SB-01`..`SB-03` directly from `statutory_permits` / `institution_profile` during `evaluateReadiness()` |
| `PIC` or `MOCK_EVALUATOR_READONLY` mutating unauthorized rows | High | Enforce `HttpGuard::requireRole` and `HttpGuard::requireCsrf` on all `/instrument` and `/psg-catalog` POST handlers |

## Open Questions

None.
