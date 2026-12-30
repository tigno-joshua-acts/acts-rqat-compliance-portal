# ACTS RQAT Compliance Portal — Agent & Quality Instructions

This workspace inherits all mandatory routing and Core Operating Behaviors from `c:\2026RQAT\AGENTS.md` (`using-agent-skills`).

Read `CONSTRAINTS.md` before writing code. Do not weaken it to make a change pass.

## Portal-Specific Guardrails

- **Protect Reference Fixtures:** Never modify, overwrite, or delete files outside `portal/` in `ACTS 2026 RQAT - Per Person Compliance Checklist\`, `Raw Evaluations Tools\`, `Document Templates\`, `RQAT Committee and PIC\`, or `CHED GP & GR Comprehensive Documentary Checklist (All Evaluation Areas).docx`.
- **Zero-Email Constraint:** Never add `mail()`, SMTP clients, or external email dispatchers.
- **Strict Zero-ISO Framing:** Never emit external quality-standard names or clause citations in UI copy, templates, logs, or docs; frame strictly under `CHED MORPHE (CMO No. 40, s. 2008)` and `CMO No. 46, s. 2012 (IQAA)`.
- **Single-Owner DB Isolation (Option B):** All schema changes belong exclusively to `actscolleges_rqat_*` via `portal/scripts/migrate.php` and `portal/sql/migrations/`. Never mutate `actscolleges_*` or `actscolleges_library_*`.
