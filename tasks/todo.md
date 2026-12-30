# Task List: ACTS RQAT Compliance Portal — Module 2 (`epic-2-ched-instrument`)

Source plan: `c:\2026RQAT\portal\tasks\plan.md` | Source spec: `c:\2026RQAT\portal\spec\SPEC-epic-2-ched-instrument.md`

---

## Phase 1: Schema, PSG Catalog & Instrument Core (`RQAT-13`, `RQAT-14`)

### Task 1: Migration `002_epic2_ched_instrument.sql` and extensible `PsgCatalogService` (`RQAT-14`)

**Description:** Create `002_epic2_ched_instrument.sql` (adding `psg_catalog`, `instrument_sections`, `application_instrument_rows`, `application_statutory_blockers`, and `application_supplemental_checks`) and implement `PsgCatalogService` to idempotently seed the `7` ACTS PSGs from `psg_catalog.json` and support creating/updating custom CHED PSGs without code changes.

**Acceptance criteria:**
- [x] `migrate.php --env=test` applies `002_epic2_ched_instrument.sql` idempotently with zero checksum drift.
- [x] `PsgCatalogService` seeds all `7` PSGs (`BSCS`, `BSIS`, `BSEMC`, `BSTM`, `BSNEd`, `BSOA`, `BPA`) and allows adding/updating custom PSGs with `program_code`, `title`, `cmo_basis`, and `total_units`.
- [x] `PsgCatalogTest` passes all assertions against `actscolleges_rqat_test`.

**Verification:**
- [x] Tests pass: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php --filter PsgCatalogTest`
- [x] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`

**Dependencies:** Epic 1 (`7458a4c`)

**Files likely touched:**
- `portal/sql/migrations/002_epic2_ched_instrument.sql`
- `portal/src/Domain/PsgCatalogService.php`
- `portal/scripts/seed.php`
- `portal/tests/Integration/PsgCatalogTest.php`
- `portal/tests/run.php`

**Estimated scope:** Medium (5 files)

---

### Task 2: Part I/II row generator, `PIC-01`..`PIC-12` mapping, and Lead-vs.-Sibling inheritance (`RQAT-13`, `RQAT-14`)

**Description:** Implement `InstrumentEngineService` methods to seed the `10` Part I and `12` Part II canonical sections from `ched_instrument_schema.json`, auto-generate all `22` checklist rows per application mapped to `PIC-01`..`PIC-12`, update row status/Drive URLs, and resolve 1-level Lead-vs.-Sibling Part I inheritance (`"Please refer to <Lead> tool"`).

**Acceptance criteria:**
- [ ] Generating instrument rows for an application creates `10` Part I rows (`APPLICATION`..`PAYMENT`) and `12` Part II rows (`ADMINISTRATION`..`IPR_POLICY`) with PIC assignments.
- [ ] Assigning a Lead application causes sibling Part I rows to resolve `"Please refer to <Lead> tool"` while preserving per-application Drive URLs; self-parenting or 2-hop chains are rejected.
- [ ] Updating a Lead Part I row status/evidence propagates to non-overridden siblings.

**Verification:**
- [ ] Tests pass: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php --filter InstrumentPartInheritanceTest`
- [ ] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`

**Dependencies:** Task 1

**Files likely touched:**
- `portal/src/Domain/InstrumentEngineService.php`
- `portal/tests/Integration/InstrumentPartInheritanceTest.php`
- `portal/tests/run.php`

**Estimated scope:** Small (3 files)

---

### Checkpoint: After Tasks 1–2 (Schema, Catalog & Inheritance)
- [ ] `check-fast.ps1` passes with `0` findings
- [ ] `migrate.php --env=test`, `PsgCatalogTest`, and `InstrumentPartInheritanceTest` pass

---

## Phase 2: Statutory Blockers, Overlays & Web UI (`RQAT-15`, `RQAT-16`)

### Task 3: `SB-01`..`SB-07` blockers, `STATUTORY_BLOCKER`/`CMO_DEFICIENCY`/`QA_ADVISORY` split, and SAS/Practicum overlays (`RQAT-15`, `RQAT-16`)

**Description:** Extend `InstrumentEngineService` with per-application `SB-01`..`SB-07` statutory blocker tracking (auto-syncing `SB-01`..`SB-03` from Epic 1 `institution_profile` / `statutory_permits`), `STATUTORY_BLOCKER` / `CMO_DEFICIENCY` / `QA_ADVISORY` readiness evaluation, and stage-aware SAS (`RA 10173`, `RA 11313`, `RA 11036`, `9:00 PM` clinic) and Practicum (`CMO 104 s. 2017`) overlays.

**Acceptance criteria:**
- [ ] `SB-01`..`SB-07` are tracked per application, `SB-01`..`SB-03` reflect live Epic 1 permit/provisional status, and any non-cleared `SB-01`..`SB-07` sets `gate4_eligible = false`.
- [ ] `QA_ADVISORY` items (`>= 15%` seating, `>= 50 Mbps`) are reported separately and never block `gate4_eligible`.
- [ ] SAS (`RA 10173`, `RA 11313`, `RA 11036`, `9:00 PM` clinic/Dental/Hospital MOAs) and Practicum (`GP` `2-3` LOIs + IAB Charter vs. `GR` notarized MOAs + student group accident insurance) sub-checks flag `CMO_DEFICIENCY` when incomplete.

**Verification:**
- [ ] Tests pass: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php --filter InstrumentBlockersOverlaysTest`
- [ ] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`

**Dependencies:** Task 2

**Files likely touched:**
- `portal/src/Domain/InstrumentEngineService.php`
- `portal/tests/Integration/InstrumentBlockersOverlaysTest.php`
- `portal/tests/run.php`

**Estimated scope:** Small (3 files)

---

### Task 4: `InstrumentController` (`/instrument`, `/psg-catalog` SSR UI) + Live HTTP E2E & Dev Seed (`RQAT-13`–`RQAT-16`)

**Description:** Implement `InstrumentController` serving `/instrument` (Part I/II rows, Lead/Sibling inheritance view, `SB-01`..`SB-07` blocker panel, SAS/Practicum sub-checks) and `/psg-catalog` (7-PSG directory + step-up custom PSG form), wire routes into `public/index.php` and `LayoutView` navigation, add `InstrumentHttpTest`, and migrate/seed `actscolleges_rqat_dev`.

**Acceptance criteria:**
- [ ] `/instrument` and `/psg-catalog` render under `CSP: default-src 'self'` with CSRF, role guards (`MOCK_EVALUATOR_READONLY` -> `403` on mutations), and 5-min step-up on custom PSG creation.
- [ ] Live HTTP E2E verifies checklist update, Lead/Sibling inheritance display, blocker evaluation, and custom PSG creation.
- [ ] `check-fast.ps1`, `migrate.php --env=dev`, `seed.php --env=dev`, and full `tests/run.php` pass with `0` failures.

**Verification:**
- [ ] Full suite: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php`
- [ ] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`

**Dependencies:** Task 3

**Files likely touched:**
- `portal/src/Http/InstrumentController.php`
- `portal/src/Http/LayoutView.php`
- `portal/public/index.php`
- `portal/tests/Integration/InstrumentHttpTest.php`
- `portal/tests/run.php`

**Estimated scope:** Medium (5 files)

---

### Checkpoint: After Tasks 3–4 (Module 2 Complete & Verified)
- [ ] `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php` passes 100% of Module 1 + Module 2 tests
- [ ] `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1` passes with `0` findings
- [ ] `CONSTRAINTS.md` Measured ratchet updated with Module 2 baseline test and assertion counts
