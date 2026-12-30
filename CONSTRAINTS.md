# Constraints — ACTS RQAT Compliance Portal

Last reviewed: 2026-12-30 by @tigno.joshua

## Floor (always enforced, no setup required)

- Every PHP source file under `portal/` begins with `declare(strict_types=1);`
- Zero error-suppression operators (`@`) on database, crypto, filesystem, or session operations, and zero checker-suppression comments (`nosemgrep`, `gitleaks:allow`, `phpstan-ignore`)
- Zero unimplemented stubs (`Not implemented`, `TODO` in shipped handlers, or empty `catch {}` blocks)
- Zero skipped or deleted tests without a documented reason in the commit message
- Zero secrets or credentials in source (`~/secrets/rqat/.env.*` or untracked `portal/.env` only; `portal/.env.example` holds placeholders only)
- Zero outbound email / SMTP calls (`mail()`, SMTP sockets, or mail libraries)
- Zero raw SQL string concatenation with variables (100% PDO prepared statements with `PDO::ATTR_EMULATE_PREPARES => false`)
- This file does not get weakened in the same change to make a failing check pass

## Enforced with numbers

| Dimension | Rule | Checked by | Runs at |
|---|---|---|---|
| PHP Syntax | Zero parse/compile errors across all `.php` files | `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1` (`D:\xampp\php\php.exe -l`) | every edit (`< 5s`) |
| Floor & Strict Types | 100% `declare(strict_types=1);`, zero stubs/suppressions/`mail()` | `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1` | every edit (`< 5s`) |
| External Regulatory & Silent-QA Hygiene | `finding_count == 0` (`SILENT_QA_ISO_LEAK == 0`, `METADATA_HYGIENE == 0`) | `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1` (runs `rqat_engine.py audit --path <file>` on every non-ignored file under `c:\2026RQAT\portal\`) | every edit & task end (`< 5s`) |
| Automated Integration & Security Tests | 100% passing suite against isolated `actscolleges_rqat_test` DB | `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php` | task end (`< 30s`), CI |
| Migration Idempotency | Clean apply + zero SHA-256 drift on repeat run | `D:\xampp\php\php.exe c:\2026RQAT\portal\scripts\migrate.php --env=test` | task end (`< 10s`), CI |
| CI DevSecOps Gate (`SCRUM-666`) | Zero Gitleaks secrets, zero High/Critical Semgrep findings, MySQL 8.0 SQL dry-run pass | `Hdjrz1/devsecops-templates@v1` (`reusable-ci-security.yml`) | CI |

## Measured, not yet enforced

| Metric | Today | Direction |
|---|---|---|
| Passing integration tests (`tests/run.php`) | 31 (Module 8 / Epic 7 final baseline) | must not fall |
| Total test assertions | 407 (Module 8 / Epic 7 final baseline) | must not fall |

## Exceptions

| ID | Rule | Path | Reason | Owner | Expires |
|---|---|---|---|---|---|
| — | — | — | No active exceptions (max lifetime: 90 days) | — | — |
