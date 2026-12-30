# Implementation Plan: `epic-12-modern-dashboard-excel-workflow` (`RQAT-58`)

- **Spec:** [SPEC-epic-12-modern-dashboard-excel-workflow.md](file:///c:/2026RQAT/portal/spec/SPEC-epic-12-modern-dashboard-excel-workflow.md)
- **Jira:** `RQAT-58` (Stories 12.1–12.4 / `RQAT-59`–`RQAT-62`)
- **Goal:** Deliver local Bootstrap 5 + ACTS theme app shell, quantifiable per-area `%` rollup, de-duplicated GP/GR progress dashboard (`/`), Excel-style CHED Evaluation Grid with `.xlsx` & `.pdf` exports (`/instrument`), and unified `/my-tasks` review queue.

---

## Architecture & Dependency Order

```
1. App\Domain\ComplianceRollupService
   └── Granular % per area (Statutory Blockers, Part I, Part II, Supplemental, CAPA) + item-weighted Overall %

2. public/assets/bootstrap.min.css + app.css + app.js + App\Http\LayoutView
   └── Modern Sidebar + Slim Topbar App Shell + Zero-Redundancy GP/GR Dashboard (/)

3. App\Domain\InstrumentXlsxExporter + InstrumentController (/instrument)
   └── Sticky-header Excel Grid + Instant Filter + Inline & Batch Save + .xlsx / .pdf Exports

4. App\Http\MyTasksController (/my-tasks) + public/index.php
   └── Unified PIC Deliverables & Committee Review Queue (Draft -> Staged -> Review -> Locked PDF -> Final)
```

---

## Key Design Decisions & Mitigations

1. **Local Bootstrap 5 (`bootstrap.min.css`):** Downloaded/stored locally under `public/assets/` so strict `CSP: default-src 'self'` stays 100% intact with zero Node build pipeline.
2. **Zero-Dependency `.xlsx` + Office COM `.pdf`:** Python `openpyxl` / stdlib OOXML writer builds the 3-sheet `.xlsx` (`Summary & Area %`, `Part I General`, `Part II Program`) and `export_readonly_pdf.ps1` converts it to read-only `.pdf`.
3. **Zero Breaking Changes:** All existing URLs, form fields, and enum values stay intact so all 35 existing tests pass.

---

## Checkpoints
1. **Slice 1 (`ComplianceRollupTest`):** `ComplianceRollupService` per-area `%` & portfolio rollup pass RED -> GREEN.
2. **Slice 2 (Bootstrap 5 Shell + Dashboard + Excel Grid + `.xlsx`/`.pdf` + `/my-tasks`):** `ExcelGridAndMyTasksTest`, `check-fast.ps1` (`finding_count: 0`), and full `tests/run.php` pass.
