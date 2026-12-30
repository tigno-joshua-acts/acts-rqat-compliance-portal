# Design System: ACTS RQAT Compliance Portal

- **Institution:** Asian Christian Technological School and Colleges, Inc. (Est. 2008)
- **Framework:** Bootstrap 5.3.3 (`bootstrap.min.css`) + ACTS Theme Overrides (`app.css`)

## Color Tokens
- **Primary Royal Blue (`--acts-royal`):** `#004684` (Topbar, primary buttons, active sidebar item, Excel grid sticky header)
- **Primary Hover (`--acts-royal-hover`):** `#003566`
- **Sky Accent (`--acts-sky`):** `#0088ce` (Topbar bottom border, KPI tile top accent, Screen Guide left border, progress bar gradient)
- **Page Background (`--bg`):** `#f4f7fb`
- **Surface (`--surface`):** `#ffffff`
- **Ink (`--text`):** `#0f172a`
- **Muted Text (`--muted`):** `#475569`
- **Border (`--border`):** `#cbd5e1`
- **Semantic Badges:** Success (`#dcfce7` / `#166534`), Warning (`#fef3c7` / `#92400e`), Error (`#fee2e2` / `#991b1b`)

## Typography & Layout
- **Font Family:** `"Segoe UI", system-ui, -apple-system, sans-serif`
- **App Shell:** 240px Left Sidebar (grouped by Overview, Program Case, Review & Finalization, Administration) + 1fr Main Panel + Sticky Footer
- **Brand Lockup:** 44x44px circular official ACTS Colleges 2008 seal on white circular backing
- **Data Grids:** Sticky-header `.excel-grid` with crisp 1px `#cbd5e1` cell borders and row status tinting
