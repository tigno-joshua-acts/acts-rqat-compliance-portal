# Implementation Plan: `epic-7-capa-resubmission` (`RQAT-7`)

- **Spec:** [SPEC-epic-7-capa-resubmission.md](file:///c:/2026RQAT/portal/spec/SPEC-epic-7-capa-resubmission.md)
- **Jira:** `RQAT-7` (Stories 7.1–7.4 / `RQAT-33`–`RQAT-36`)
- **Goal:** Deliver Post-RQAT Deficiency Remediation (CAPA), PIC Directives (`ACTS-YYYY-LTR-NNN`), Staging/Link Hygiene, Pre-Filled Evaluation Instrument Exporter, and Mock RQAT Walkthrough + Gate C Hardening Report.

---

## Architecture & Dependency Order

```
008_epic7_capa_resubmission.sql (rqat_evaluations, capa_findings, gate_c_hardening_reports)
        │
        ▼
App\Domain\CapaResubmissionService
  ├── ingestEvaluation() / decomposeFindings()       (Story 7.1)
  ├── generatePicDirective() / advanceLifecycle()    (Story 7.2)
  ├── evaluateStagingHygiene() / exportPacket()      (Story 7.3)
  └── recordMockWalkthrough() / signGateCHardening() (Story 7.4)
        │
        ▼
App\Http\CapaController + LayoutView (/capa) + public/index.php
```

---

## Key Design Decisions & Mitigations

1. **Reuse Existing Hygiene Scanner:** `CapaResubmissionService::evaluateStagingHygiene()` calls `HygieneScannerService::scanFile()` and `assertValidPdf()` on staged files, plus checks non-zero `filesize()`, `https://` URLs, and `viewer_access_verified = 1`, avoiding duplicate OOXML/PDF logic.
2. **Strict Lifecycle Ordering:** `Draft -> Signed -> GDrive` transitions validate prerequisites (`Signed` requires `Draft = DONE`; `GDrive` requires `Signed = DONE`) so Attachment A checklists cannot skip committee sign-off.
3. **Hard Gate C Export Block:** `exportResubmissionPacket()` verifies `gate_c_hardening_reports.status === 'SIGNED_READY'`, zero `NOT_COMPLIED` or `PENDING` mock findings, and zero staging hygiene failures before generating Cover Letter, Omnibus Affidavit summary, Document Access Directory, and `"DOCUMENTS REQUIRED"` URL bindings.
4. **In-Portal & Zero-Email:** All directives (`ACTS-YYYY-LTR-NNN`), Attachment A tables, and overdue flags render inside `/capa` with strict CSP (`default-src 'self'`), CSRF, and RBAC.

---

## Checkpoints
1. **Slice 1 (`CapaResubmissionTest`):** Migration `008_epic7_capa_resubmission.sql` + `CapaResubmissionService` pass RED -> GREEN tests.
2. **Slice 2 (`CapaHttpTest` + Full Regression):** `CapaController`, `/capa*` routes, `LayoutView` nav link, `check-fast.ps1` (`finding_count: 0`), `migrate.php --env=dev`, and full `tests/run.php` pass.
