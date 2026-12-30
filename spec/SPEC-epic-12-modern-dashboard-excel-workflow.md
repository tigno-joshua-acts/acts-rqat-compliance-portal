# Spec: `epic-12-modern-dashboard-excel-workflow` (ACTS RQAT Compliance Portal — V2 UX)

- **Module ID:** `epic-12-modern-dashboard-excel-workflow`
- **Jira Epic:** *(Pending spec refinement — to be created in Sprint 4 after approval)*
- **Depends On:** `epic-1-governance-auth` through `epic-11-guided-ux`
- **Governing Basis:** Official CHED Evaluation Instrument Part I & II (`MORPHE CMO No. 40, s. 2008`, `CMO No. 25, s. 2015`, `CMO No. 02, s. 2014`), 5-Gate Committee Review & Anti-Self-Review rules, and WCAG AA / strict CSP (`default-src 'self'`).

---

## Assumptions

ASSUMPTIONS I'M MAKING:
1. **Local Bootstrap 5 + Native `app.css` App Shell:** We use a local precompiled `public/assets/bootstrap.min.css` (Bootstrap 5, zero Node build, 100% `CSP: default-src 'self'` compliant) paired with ACTS royal/sky-blue theme overrides, sidebar layout, progress bars, and Excel grid styles in `public/assets/app.css` + vanilla ES module `public/assets/app.js`.
2. **Deterministic Percentage Formula:** Each area's compliance `%` is calculated strictly from database records:
   - `Statutory Blockers %` = `cleared_count / 7 * 100`
   - `Part I General %` = `complied_part1_sections / total_part1_sections * 100` (honoring Lead-Sibling inheritance)
   - `Part II Program %` = `complied_part2_sections / total_part2_sections * 100`
   - `CAPA Remediation %` = `complied_findings / total_findings * 100` (or `100%` if `0` open findings)
   - `Overall Readiness %` = weighted or simple average across all checklist items (`total_complied / total_items * 100`).
3. **Excel & PDF Export Engine:** `.xlsx` export of the CHED Evaluation Instrument builds a 3-sheet workbook (`Summary & Area %`, `Part I General`, `Part II Program`) via Python (`openpyxl` or stdlib OOXML writer), audited for `finding_count: 0`. `.pdf` export converts that `.xlsx` to a read-only PDF via the existing `export_readonly_pdf.ps1` Office COM pipeline.
4. **Backward-Compatible Routes:** Existing URLs (`/`, `/institution`, `/applications`, `/instrument`, `/curriculum`, `/calculators`, `/vault`, `/workflow`, `/capa`, `/roadmap`, `/roster`, `/psg-catalog`) remain intact so all 35 existing tests stay green.
-> Correct me now or I'll proceed with these.

---

## Objective

Upgrade the ACTS RQAT Compliance Portal from a basic multi-form MVP into a **modern, zero-redundancy, Excel-grade compliance workspace** where:
1. **Quantifiable Per-Area `%` & Multi-Program GP/GR Dashboard (`/`):** Leadership and PICs see overall `%` readiness and per-area `%` breakdowns across all active `GP` and `GR` programs (`BSCS`, `BSEMC`, `BSIS`, etc.) on one clean dashboard with zero redundant summary cards.
2. **Modern Sidebar App Shell & Zero Screen Redundancy:** Replace stacked horizontal bars/duplicate cards with a grouped Left Sidebar, a slim Top Case Bar (Active Program switcher + User/Role), and one concise context header per page.
3. **Excel-Like CHED Evaluation Tool (`/instrument` + `.xlsx` Export):** Render Part I & Part II as a sticky-header spreadsheet grid matching the official CHED Evaluation Instrument columns (`Area` | `Minimum Requirements` | `Documents Required` | `Observations` | `Complied / Not Complied` | `Remarks / Recommendations` | `PIC`), with instant filtering, inline editing, and a **Download `.xlsx`** export.
4. **Unified "My Tasks & Document Review Queue" (`/my-tasks` or `/` tab):** Let every PIC, Chair, Co-Chair, and VPAA track, update, and review assigned documents in one linear flow (`Draft -> Staged Link/File -> Committee Review -> Locked PDF -> Final Packet Ready`) until finalization.

---

## Scope & Functional Requirements

### 1. Granular Compliance Rollup Service (`ComplianceRollupService`)
- Computes per-application metrics (`calculateApplicationRollup(int $applicationId)`):
  - `overall_pct` (float, 0.0–100.0)
  - `areas`:
    - `statutory_blockers` (`cleared`, `total`, `pct`)
    - `part_1_general` (`complied`, `total`, `pct`, `inherited_from_lead`)
    - `part_2_program` (`complied`, `total`, `pct`)
    - `supplemental_checks` (`complied`, `total`, `pct`)
    - `capa_remediation` (`complied`, `total`, `pct`)
  - `open_blockers_count`, `needs_fix_count`, `gate4_eligible`.
- Computes `listPortfolioRollups()` across all active `GP` and `GR` applications for the `/` dashboard.

### 2. Modern App Shell & De-Duplicated `/` Dashboard
- **Sidebar Navigation (`LayoutView.php`):**
  - *Overview:* `GP / GR Dashboard` (`/`), `My Tasks & Reviews` (`/my-tasks`)
  - *Program Case:* `1. School Permits` (`/institution`), `2. Programs & Fees` (`/applications`), `3. Evaluation Tool (Grid)` (`/instrument`), `4. Curriculum & Numbers` (`/curriculum`, `/calculators`)
  - *Finalization:* `5. Document Vault` (`/vault`), `6. Committee Review` (`/workflow`), `7. CAPA & Gate C` (`/capa`), `GR Roadmap` (`/roadmap`)
  - *Admin:* `Committee Roster` (`/roster`), `PSG Catalog` (`/psg-catalog`)
- **De-Duplicated `/` Dashboard (`GovernanceController::showOverview()`):**
  - Top KPI strip: Active Programs (`GP` / `GR`), Portfolio Average `%`, Open Statutory Blockers, Pending CAPA Findings.
  - **Active GP & GR Programs Table:** Program, Stage (`GP`/`GR`), Overall Progress Bar (`%`), Per-Area `%` pills (`Blockers %`, `Part I %`, `Part II %`, `CAPA %`), and `"Open Evaluation Grid"` / `"Fix Findings"` actions.
  - Removes duplicate 3-card + 7-row repetition.

### 3. Excel-Style CHED Evaluation Grid & `.xlsx` Export (`/instrument`)
- **Grid Columns (matching official CHED Evaluation Tool):**
  `Part & Area` | `Minimum Requirements & Governing Basis` | `Documents Required (Drive Links)` | `Observations` | `Complied / Not Complied` | `Remarks / Severity` | `PIC` | `Save`
- **Spreadsheet UX (`app.css` + `app.js`):**
  - Sticky `<thead>`, crisp grid cell borders, zebra striping, status color tinting (`COMPLIED` green tint, `NOT_COMPLIED` red tint), and instant client-side filter bar (`All` / `Part I` / `Part II` / `Needs Fix` / `Complied` / `PIC` / text search).
  - Supports both per-row inline `Save` and a batch **"Save All Changes"** action.
- **`.xlsx` & `.pdf` Exports (`GET /instrument/export-xlsx?application_id=<id>` & `GET /instrument/export-pdf?application_id=<id>`):**
  - Generates a 3-sheet `.xlsx` workbook (`Summary & Area %`, `Part I General`, `Part II Program`) matching the official CHED columns and pre-filled Drive links/statuses, plus a read-only `.pdf` export.

### 4. Unified "My Tasks & Document Review Queue" (`/my-tasks`)
- Aggregates the logged-in officer's assigned items across `application_instrument_rows` (by `pic_code`), `capa_findings` (`lead_pic_officer_id` / `joint_pic_officer_id`), and `workflow_deliverables` (items awaiting their independent review under the 4 anti-self-review rules).
- Shows each item's exact progress state (`Draft -> Staged -> Review -> Locked PDF -> Final`) with direct inline action buttons so users don't have to hunt across 4 screens.

---

## Tech Stack & Commands

- **Backend:** Native PHP `8.2.12` (`declare(strict_types=1);`, PDO `mysql`, `ATTR_EMULATE_PREPARES => false`).
- **Frontend:** Local Bootstrap 5 (`public/assets/bootstrap.min.css`) + ACTS CSS overrides (`public/assets/app.css`) + Vanilla ES Module (`public/assets/app.js`, strict CSP `default-src 'self'`).
- **Commands:**
  - Fast Check: `powershell -NoProfile -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
  - Full Test Suite: `php c:\2026RQAT\portal\tests\run.php`

---

## Project Structure (Additions & Updates)

```
portal/
├── public/assets/
│   ├── app.css                         (modern sidebar shell, progress bars, Excel grid)
│   └── app.js                          (Excel grid instant filter, sidebar toggle)
├── src/Domain/
│   ├── ComplianceRollupService.php     (per-area % & portfolio rollup)
│   └── InstrumentXlsxExporter.php      (official CHED Evaluation Tool .xlsx export)
├── src/Http/
│   ├── LayoutView.php                  (Sidebar + Slim Topbar app shell)
│   ├── GovernanceController.php        (de-duplicated GP/GR dashboard)
│   ├── InstrumentController.php        (Excel grid + /instrument/export-xlsx)
│   └── MyTasksController.php           (/my-tasks unified tracking & review queue)
└── tests/Integration/
    ├── ComplianceRollupTest.php
    └── ExcelGridAndMyTasksTest.php
```

---

## Code Style & Testing Strategy

- Strict types (`declare(strict_types=1);`), prepared statements only, zero `@` suppression, strict CSP (`default-src 'self'`), zero forbidden terminology.
- Tests cover:
  - `ComplianceRollupTest`: exact `%` calculations (0%, partial, 100%, Lead-Sibling Part I inheritance) across multiple GP/GR applications.
  - `ExcelGridAndMyTasksTest`: `/` GP/GR dashboard rendering without duplicate blocks, `/instrument` Excel grid + `/instrument/export-xlsx` valid `.xlsx` ZIP/sheet verification, and `/my-tasks` PIC/reviewer queue filtering.

---

## Boundaries

- **Always do:** Keep existing routes & POST enum values working; run `check-fast.ps1` (`finding_count: 0`) and full `tests/run.php`.
- **Ask first:** Modifying existing database schema tables (Epic 12 reads existing tables cleanly without requiring new migrations unless approved).
- **Never do:** Add external CDN CSS/JS frameworks, inline `<script>`/`<style>`, `@` suppression, or forbidden terminology.

---

## Success Criteria

1. `ComplianceRollupService` computes exact per-area `%` and overall `%` across all active GP and GR applications.
2. `/` displays the unified **GP & GR Compliance Dashboard** with progress bars and zero redundant cards/step-lists.
3. All pages use the modern Sidebar + Slim Topbar shell.
4. `/instrument` renders as a filterable, sticky-header Excel-like Evaluation Grid and exports a valid `.xlsx` Evaluation Tool file.
5. `/my-tasks` lists each user's assigned deliverables and pending committee reviews in one place.
6. `check-fast.ps1` (`finding_count: 0`) and all `tests/run.php` tests pass.

---

## Out of Scope (Deferred)

- Real-time WebSocket live multi-user cell locking (V2; standard optimistic POST/save handles concurrent PIC updates cleanly).

---

## Open Questions

None — refined to use item-weighted `Overall %`, inline + batch row saving, 3-sheet `.xlsx` export, and read-only `.pdf` export.
