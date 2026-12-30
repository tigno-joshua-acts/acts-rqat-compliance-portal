# Spec: `epic-11-guided-ux` (ACTS RQAT Compliance Portal — V1)

- **Module ID:** `epic-11-guided-ux`
- **Jira Epic:** `RQAT-49` (Stories 11.1–11.4 / `RQAT-54`–`RQAT-57`)
- **Depends On:** `epic-1-governance-auth` through `epic-10-existing-findings-seeder`
- **Governing Basis:** Plain-English guided UX for ACTS Colleges (`Asian Christian Technological School and Colleges, Inc.`) staff under strict CSP (`default-src 'self'`) and WCAG AA contrast.

---

## Assumptions

ASSUMPTIONS I'M MAKING:
1. **Zero Breaking Route or Enum Changes:** All existing URLs (`/`, `/institution`, `/roster`, `/applications`, `/instrument`, `/curriculum`, `/calculators`, `/workflow`, `/roadmap`, `/capa`, `/psg-catalog`, `/vault`) and backend POST enum values (`HELD_IN_ABEYANCE`, `COMPLIED`, `NOT_COMPLIED`, `PENDING`, etc.) remain unchanged so all 34 existing tests stay green.
2. **Additive Plain-English & Screen-Guide Layer:** Rather than removing existing heading phrases tested by integration suites, we enrich `LayoutView` and each controller with a unified `LayoutView::screenGuide(...)` banner (*What this screen does* + *Next Step ->*), clear numbered navigation labels, human-readable `<option>` labels (keeping exact `value="..."`), and helpful `<input placeholder="...">` examples.
3. **6-Step Overview Journey (`/`):** `GovernanceController::showOverview()` displays a numbered 6-step checklist backed by live DB counts (`institution_permits`, `applications`, `application_instrument_rows`, `faculty_members`, `artifacts`, `capa_findings`).
-> Correct me now or I'll proceed with these.

---

## Objective

Make the ACTS RQAT Compliance Portal **fully guided in clean, simple English** so any staff member (PIC, Dean, Secretariat, HR, Librarian, or VPAA) immediately knows:
1. **Where to start & what comes next (Story 11.1):** Home Overview (`/`) shows a 6-step checklist (*Step 1: Check School Permits* -> *Step 2: Register Programs* -> *Step 3: Fill Out CHED Checklist* -> *Step 4: Check Faculty, Curriculum & Library Numbers* -> *Step 5: Upload & Approve Files* -> *Step 6: Fix CHED Findings & Export Resubmission Packet*) with `Ready` / `Action Needed` status and a direct button.
2. **What each screen is for (Story 11.2):** Top navigation uses numbered, plain-English labels, and every page displays a consistent `Screen Guide` card explaining the page in 1–2 plain sentences plus a `Next Step ->` link.
3. **What every dropdown & input means (Story 11.3):** Technical dropdown options (`HELD_IN_ABEYANCE` -> `Held for Corrections (HELD_IN_ABEYANCE)`, `COMPLIED` -> `Complied / Ready`, `NOT_COMPLIED` -> `Needs Fix`) and form fields (`Page Citation`, `Instrument Row`, `Directive Ref`, `Google Drive URL`, `Staged File Path`) include plain-English labels and concrete examples.
4. **Clear empty states & regression safety (Story 11.4):** Every workspace tab shows an actionable empty-state prompt when no program or evaluation is selected, verified by `GuidedUxTest` and the full 34+ test suite.

---

## Tech Stack & Commands

- **Backend & Views:** Native PHP `8.2.12` (`declare(strict_types=1);`), `App\Http\LayoutView` + `src/Http/*Controller.php`, CSS in `public/assets/app.css`.
- **Commands:**
  - Fast Check: `powershell -NoProfile -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
  - Full Test Suite: `php c:\2026RQAT\portal\tests\run.php`

---

## Project Structure (Updates)

```
portal/
├── public/assets/app.css                 (screen-guide, step-list, helper-hint styles)
├── src/Http/
│   ├── LayoutView.php                    (plain-English nav + screenGuide() helper)
│   ├── GovernanceController.php          (6-step Overview + Screen Guides)
│   ├── RosterAdminController.php         (Screen Guide)
│   ├── InstrumentController.php          (Screen Guide + plain-English options)
│   ├── CurriculumController.php          (Screen Guide + empty-state prompt)
│   ├── CalculatorController.php          (Screen Guide + empty-state prompt)
│   ├── WorkflowController.php            (Screen Guide + empty-state prompt)
│   ├── RoadmapController.php             (Screen Guide + empty-state prompt)
│   ├── CapaController.php                (Screen Guide + plain-English labels & placeholders)
│   └── VaultController.php               (Screen Guide + plain-English labels)
└── tests/Integration/
    └── GuidedUxTest.php
```

---

## Code Style & Testing Strategy

- Strict types (`declare(strict_types=1);`), `LayoutView::e()` escaping on all dynamic text, zero inline `<style>`/`<script>` (CSP `default-src 'self'`), zero `@` suppression, zero forbidden terminology.
- `GuidedUxTest` verifies `/` 6-step checklist, plain-English navigation labels, `Screen Guide` + `Next Step` banners across all workspace routes, plain-English dropdown labels, and input placeholders over live HTTP.

---

## Boundaries

- **Always do:** Keep existing HTTP route paths and POST `value="..."` attributes intact; run `check-fast.ps1` (`finding_count: 0`) and full `tests/run.php`.
- **Ask first:** Changing database tables or removing any existing route/method signature.
- **Never do:** Add client-side frameworks, inline scripts/styles, or forbidden terminology.

---

## Success Criteria

1. Home Overview (`/`) renders the 6-step Compliance Journey with live DB completion indicators and direct action buttons.
2. Top navigation displays plain-English labels and every workspace screen displays a `Screen Guide` + `Next Step ->` banner.
3. Technical dropdowns/inputs on `/instrument` and `/capa` display plain-English labels and clear placeholder examples.
4. `GuidedUxTest` + all existing tests pass in `tests/run.php` and `check-fast.ps1` passes (`finding_count: 0`).

---

## Out of Scope (Deferred)

- Interactive JS tour/popover library (server-rendered HTML `Screen Guide` cards + step checklist keep zero JS bloat and strict CSP).

---

## Open Questions

None — all requirements trace directly to `Epic 11` (`RQAT-49`, Stories 11.1–11.4).
