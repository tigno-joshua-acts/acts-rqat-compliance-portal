# Implementation Plan: `epic-10-existing-findings-seeder` (`RQAT-48`)

- **Spec:** [SPEC-epic-10-existing-findings-seeder.md](file:///c:/2026RQAT/portal/spec/SPEC-epic-10-existing-findings-seeder.md)
- **Jira:** `RQAT-48` (Stories 10.1–10.4 / `RQAT-50`–`RQAT-53`)
- **Goal:** Pre-populate `BSCS` (Lead), `BSEMC` (Sibling), and `BSIS` (Sibling) applications, real CHED-NCR December 10, 2026 evaluation records & findings, and `ACTS-2026-LTR-001`..`012` PIC checklists idempotently via `scripts/seed.php`.

---

## Architecture & Dependency Order

```
scripts/fixtures/existing_rqat_seed.json (audited BSCS/BSEMC/BSIS baseline)
        │
        ▼
App\Domain\ExistingFindingsSeeder::seedFromJson(PDO $pdo, string $fixturePath)
  ├── Upsert BSCS (Lead) + BSEMC & BSIS (Siblings) in applications
  ├── Seed baseline Part I/II instrument_responses (Drive URLs + status)
  ├── Insert rqat_evaluations (CHED-NCR-2026-IP-BSCS/BSEMC/BSIS, 2026-12-10)
  └── Insert capa_findings mapped to PIC-01..PIC-12 -> officers.officer_id
        │
        ▼
scripts/seed.php (--env=dev / --env=test) + ExistingFindingsSeederTest
```

---

## Key Design Decisions & Mitigations

1. **Zero Schema Changes:** Reuses `applications`, `instrument_responses`, `rqat_evaluations`, `capa_findings`, and `pic_deliverable_mappings` from Epics 1, 2, and 7.
2. **Non-Destructive Idempotency:** Uses `SELECT` / `INSERT IGNORE` on natural keys (`program_code + stage`, `evaluation_id + finding_code`, `application_id + section_code`) so existing user progress is never overwritten on repeat runs.
3. **Real Grounded Extraction:** Extracts actual `Not Complied` / `Complied` remarks, Part I/II citations, and Google Drive links from `Evaluation-Tool_BSCS.docx.pdf`, `Evaluation-Tool_BSEMC.docx.pdf`, and `Evaluation-Tool_BSIS.docx.pdf`.

---

## Checkpoints
1. **Slice 1 (`ExistingFindingsSeederTest` + `seed.php`):** Fixture + `ExistingFindingsSeeder` + `seed.php` integration pass RED -> GREEN tests, idempotent repeat run, `check-fast.ps1` (`finding_count: 0`), `seed.php --env=dev`, and full `tests/run.php`.
