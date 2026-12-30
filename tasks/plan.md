# Implementation Plan: `epic-11-guided-ux` (`RQAT-49`)

- **Spec:** [SPEC-epic-11-guided-ux.md](file:///c:/2026RQAT/portal/spec/SPEC-epic-11-guided-ux.md)
- **Jira:** `RQAT-49` (Stories 11.1–11.4 / `RQAT-54`–`RQAT-57`)
- **Goal:** Deliver a **Case-Management Guided UX** in plain English where each Program Application (`BSCS`, `BSEMC`, `BSIS`) is tracked as an Active Case across a shared Step Bar (`1. School Permits -> 2. Programs -> 3. CHED Checklist -> 4. Numbers Check -> 5. Files -> 6. Approvals -> 7. Fix CHED Findings`), with a 6-step Overview (`/`), `Screen Guide` banners, plain-English dropdowns/placeholders, and actionable empty states.

---

## Architecture & Dependency Order

```
App\Http\LayoutView
  ├── Plain-English Top Navigation (keeping all existing URLs)
  ├── caseStepBar(int $activeAppId, int $currentStep)  [Case-Management wizard bar]
  └── screenGuide(string $whatItDoes, string $nextLabel, string $nextUrl)
        │
        ▼
Controllers (Governance, RosterAdmin, Instrument, Curriculum, Calculator, Vault, Workflow, Capa, Roadmap)
  ├── GovernanceController::showOverview() -> 6-Step Case Journey + Active Case Picker
  ├── Plain-English <option> labels & concrete <input placeholder="..."> examples
  └── Actionable empty-state prompts when no application/evaluation is selected
        │
        ▼
public/assets/app.css + tests/Integration/GuidedUxTest.php
```

---

## Key Design Decisions & Mitigations

1. **Case-Management Wizard Bar (Non-Blocking Parallel Work):** Instead of locking tabs behind a strict linear wizard (which would block the 12 parallel PICs), `LayoutView::caseStepBar()` carries `?application_id=<id>` across all steps so a user can walk through Steps 1–7 sequentially like a wizard *or* jump directly to their assigned PIC area on the active program case.
2. **Zero Breaking Changes:** All existing URLs and POST enum `value="..."` strings remain untouched so all 34 existing tests stay green.

---

## Checkpoints
1. **Slice 1 (`LayoutView` + `app.css` + `GovernanceController` Overview + `GuidedUxTest`):** Case Step Bar, `screenGuide()`, 6-step `/` Overview, and plain-English nav pass RED -> GREEN.
2. **Slice 2 (All Workspace Controllers + Final Regression):** Plain-English labels, placeholders, `Screen Guide` banners, and empty states across all controllers; `check-fast.ps1` (`finding_count: 0`) and full `tests/run.php` pass.
