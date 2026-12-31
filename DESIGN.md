# ACTS Colleges RQAT Compliance Portal — Design System (`DESIGN.md`)

## 1. Brand & Aesthetic Direction
- **Style:** Minimalism & Swiss Institutional Style (high contrast, structured grid, clean whitespace, audit-ready clarity)
- **Institution:** Asian Christian Technological School and Colleges, Inc. (Est. 2008)
- **Domain:** Philippine Private HEI CHED-NCR RQAT Compliance Portal

## 2. Color Tokens (`public/assets/app.css`)
| Token | Hex | Usage |
| :--- | :--- | :--- |
| `--acts-royal` | `#004684` | Primary brand, topbar, active sidebar item, primary CTA |
| `--acts-royal-hover` | `#003566` | Primary button & link hover |
| `--acts-sky` | `#0088ce` | Topbar accent border, KPI tile top bar, secondary highlight |
| `--bg` | `#f4f7fb` | Application canvas background |
| `--surface` | `#ffffff` | Cards, tables, modals, print sheets |
| `--surface-subtle` | `#f8fafc` | Modal headers/footers, subtle table headers |
| `--text` | `#0f172a` | Primary body & heading text |
| `--muted` | `#475569` | Secondary labels, helper copy, metadata |
| `--border` | `#cbd5e1` | Card & table dividers |
| `--input-border` | `#748395` | Form input/control borders (>= 3:1 WCAG 1.4.11 contrast) |
| `--ok-bg` / `--ok-text` | `#dcfce7` / `#166534` | Finalized / Complied status |
| `--warn-bg` / `--warn-text` | `#fef3c7` / `#92400e` | Drafting / For Review / In Progress |
| `--err-bg` / `--err-text` | `#fee2e2` / `#991b1b` | Not Complied / Blocker / Overdue |
| Focus Ring | `3px solid #2563eb` | `:focus-visible` with `2px` offset |

## 3. Typography & Numeric Alignment
- **Font Stack:** `"Segoe UI", system-ui, -apple-system, sans-serif` (or `Lexend` / `Source Sans 3` where bundled)
- **Monospace:** `ui-monospace, Consolas, monospace` for TOTP/reference codes
- **Tabular Numerals:** `font-variant-numeric: tabular-nums` enforced on `.kpi-value`, `.nav-pill`, `.data-table td`, `.ched-eval-table td`, and `.pchk-table td`

## 4. Accessibility & Interaction Standards (WCAG 2.2 AA)
- **Modal Focus Management:** `openModal()` moves focus inside the dialog, traps `Tab`/`Shift+Tab`, closes on `Escape`, and restores focus to the triggering element on close.
- **Touch & Target Sizing:** Minimum `44px` height on primary auth submit buttons, `>= 40px` close buttons, `nowrap` on critical compound terms (`Hard-Stop`), and `flex-wrap: wrap` on metadata rows.
- **Async Feedback:** `[data-api-form]` disables the submit button and sets `aria-busy="true"` (`Saving...`) while requests are in flight.
- **Motion:** `@media (prefers-reduced-motion: reduce)` disables transitions and animations.

## 5. Print Preview Media Rules
- Dynamic `@page` sizing for **Short (`8.5in x 11in`)** and **Folio (`8.5in x 13in`)** in both **Portrait** and **Landscape** orientations.
- Granular `Customize Details` popover toggles for Drive links, status tags, CMO basis, remarks/findings, signatories, descriptions, and cover directive.
