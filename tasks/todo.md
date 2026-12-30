# Task List: ACTS RQAT Compliance Portal — Module 1 (`epic-1-governance-auth`)

Source plan: `c:\2026RQAT\portal\tasks\plan.md` | Source spec: `c:\2026RQAT\portal\spec\SPEC-epic-1-governance-auth.md`

---

## Phase 1: Foundation, Migrations & Dual-Hat Roster (`RQAT-10`)

### Task 1: Fast quality gate, env/PDO bootstrap, and zero-leak health probe

**Description:** Create the untracked-secret environment template, `check-fast.ps1` quality gate (enforcing `php -l`, `declare(strict_types=1);`, floor guards, and per-file `rqat_engine.py audit`), PDO `utf8mb4` bootstrapper, zero-leak `/api/health.php`, and the `tests/run.php` test harness runner.

**Acceptance criteria:**
- [x] `check-fast.ps1` validates `php -l`, `declare(strict_types=1);`, floor rules (zero `@` suppression, `mail()`, stubs), and per-file `rqat_engine.py audit` in `< 5s`, failing on a deliberate violation and passing on a clean control.
- [x] `bootstrap.php` loads `~/secrets/rqat/.env.*` or untracked `portal/.env` and creates `utf8mb4` PDO connections with `PDO::ATTR_EMULATE_PREPARES => false`.
- [x] `/api/health.php` returns generic `200 {"status":"ok"}` or zero-leak `503` without credentials, hostnames, or stack traces.

**Verification:**
- [x] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
- [x] Test runner: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php`

**Dependencies:** None

**Files likely touched:**
- `portal/.env.example`
- `portal/scripts/check-fast.ps1`
- `portal/src/bootstrap.php`
- `portal/public/api/health.php`
- `portal/tests/run.php`

**Estimated scope:** Medium (5 files)

---

### Task 2: Idempotent migration runner and Epic 1 MySQL schema

**Description:** Implement `scripts/migrate.php` with SHA-256 checksum drift detection and author `001_epic1_governance_and_auth.sql` defining all 14 Epic 1 tables in `actscolleges_rqat_*` (`utf8mb4_unicode_ci`).

**Acceptance criteria:**
- [x] `migrate.php --env=test` creates all 14 Epic 1 tables in `actscolleges_rqat_test` (`utf8mb4_unicode_ci`) and records SHA-256 checksums in `schema_migrations`.
- [x] Repeat execution applies `0` migrations cleanly while any checksum mismatch raises a non-zero drift error.
- [x] Foreign keys prevent deleting `officers` rows referenced by role assignments or security audit records.

**Verification:**
- [x] Tests pass: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php --filter MigrationTest`
- [x] Repeat check: `D:\xampp\php\php.exe c:\2026RQAT\portal\scripts\migrate.php --env=test` (twice)

**Dependencies:** Task 1

**Files likely touched:**
- `portal/scripts/migrate.php`
- `portal/sql/migrations/001_epic1_governance_and_auth.sql`
- `portal/tests/Integration/MigrationTest.php`

**Estimated scope:** Small (3 files)

---

### Task 3: Multi-institute roster, dual-hat matrix, and bootstrap admin seeder (`RQAT-10`)

**Description:** Build `RosterRepository` and idempotent `scripts/seed.php` loading `IICT` & `IMPS`, all 18 ACTS officers, 12 PIC deliverable mappings, committee roles, and `dual_hat_conflict_keys` from `acts_profile.json`, plus one-time CLI bootstrap activation for `TIGNO, JOSHUA`.

**Acceptance criteria:**
- [x] `seed.php` idempotently populates `IICT` & `IMPS`, 18 ACTS officers, 12 PIC deliverable mappings, committee roles, and `dual_hat_conflict_keys` from `acts_profile.json`.
- [x] Supports multi-role officers without duplicate officer rows and exposes dual-hat conflict keys for downstream anti-self-review routing.
- [x] Prints a single-use 48h CLI activation token/URL for bootstrap `MIS_ADMIN` (`TIGNO, JOSHUA`) storing only `SHA-256(token)` with zero hardcoded passwords.

**Verification:**
- [x] Tests pass: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php --filter RosterSeedTest`
- [x] Runtime check: `D:\xampp\php\php.exe c:\2026RQAT\portal\scripts\seed.php --env=test`

**Dependencies:** Task 2

**Files likely touched:**
- `portal/src/Domain/RosterRepository.php`
- `portal/scripts/seed.php`
- `portal/tests/Integration/RosterSeedTest.php`
- `portal/tests/run.php`

**Estimated scope:** Medium (4 files)

---

### Checkpoint: After Tasks 1–3 (Foundation & Roster)
- [x] `check-fast.ps1` passes with `0` syntax, floor, or Silent-QA findings
- [x] `migrate.php --env=test` and `seed.php --env=test` run idempotently and Tasks 1–3 tests pass

---

## Phase 2: Zero-Email Auth, Mandatory RFC 6238 TOTP & Server-Side RBAC (`RQAT-41`, `RQAT-42`, `RQAT-43`)

### Task 4: RFC 6238 TOTP engine, AES-256-GCM crypto, and offline SVG QR renderer (`RQAT-42`)

**Description:** Implement `CryptoService` (AES-256-GCM secret encryption & `SHA-256` token digests), `TotpService` (160-bit Base32 secret generation, RFC 6238 SHA-1 verification with atomic `last_used_time_slice` replay guard, and 8 Argon2id recovery codes), and pure-PHP `QrSvgRenderer` for offline QR generation.

**Acceptance criteria:**
- [x] Matches RFC 6238 SHA-1 6-digit test vectors, encrypts 160-bit TOTP secrets with `AES-256-GCM`, and renders self-contained `<svg>` QR codes with zero external URLs.
- [x] Blocks replaying a 6-digit code within the same `30s` slice via atomic `last_used_time_slice` updates.
- [x] Generates 8 Argon2id-hashed recovery backup codes and burns each code upon single use.

**Verification:**
- [x] Tests pass: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php --filter TotpCryptoTest`
- [x] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`

**Dependencies:** Task 2

**Files likely touched:**
- `portal/src/Security/CryptoService.php`
- `portal/src/Security/TotpService.php`
- `portal/src/Security/QrSvgRenderer.php`
- `portal/tests/Integration/TotpCryptoTest.php`

**Estimated scope:** Medium (4 files)

---

### Task 5: Zero-email invite activation, Argon2id login, rate limiter, and password recovery (`RQAT-41`)

**Description:** Implement MySQL-backed `RateLimiter` and `AuthService` covering invite-only activation (`48h` one-time token + password `>= 12` chars + live TOTP verification), Argon2id login with anti-enumeration errors, zero-email password recovery, and deactivation/handover revocation.

**Acceptance criteria:**
- [x] Blocks public registration and expired/reused activation tokens, requiring password (`>= 12` chars, Argon2id) plus live TOTP verification during activation with zero outbound emails.
- [x] Enforces `<= 10` failed login/recovery attempts per 15 minutes (`429`) per `login_id` and IP with identical generic error responses.
- [x] Completes zero-email password reset (TOTP + 1 recovery code OR admin 15m reset token) and revokes active sessions on reset or deactivation while preserving officer records.

**Verification:**
- [x] Tests pass: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php --filter AuthLifecycleTest`
- [x] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`

**Dependencies:** Task 3, Task 4

**Files likely touched:**
- `portal/src/Security/RateLimiter.php`
- `portal/src/Security/AuthService.php`
- `portal/tests/Integration/AuthLifecycleTest.php`

**Estimated scope:** Medium (3 files)

---

### Task 6: Hardened sessions, CSRF, 5-minute step-up, and server-side RBAC guards (`RQAT-43`)

**Description:** Implement `SessionManager` (server-validated `auth_sessions`, `30m` idle / `8h` absolute expiry, `HttpOnly`/`SameSite=Lax`/`Secure` cookie flags, `step_up_verified_at`) and `HttpGuard` (CSP/security headers, `hash_equals` CSRF check, 8-role RBAC guard, and 5-minute step-up enforcement).

**Acceptance criteria:**
- [x] Enforces `30m` idle / `8h` absolute server-validated sessions (`HttpOnly`, `SameSite=Lax`, `Secure` on HTTPS), CSRF validation on mutations, and `CSP: default-src 'self'` headers.
- [x] Enforces least-privilege permissions across all 8 roles (`403` on unauthorized or `MOCK_EVALUATOR_READONLY` mutations) and binds actions strictly to server-authenticated `officer_id`.
- [x] Requires `step_up_verified_at <= 300s` (`403 STEP_UP_REQUIRED`) for invite/reset issuance, TOTP reset, role edits, and signatory updates.

**Verification:**
- [x] Tests pass: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php --filter SessionRbacTest`
- [x] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`

**Dependencies:** Task 5

**Files likely touched:**
- `portal/src/Security/SessionManager.php`
- `portal/src/Security/HttpGuard.php`
- `portal/tests/Integration/SessionRbacTest.php`
- `portal/tests/run.php`

**Estimated scope:** Medium (4 files)

---

### Checkpoint: After Tasks 4–6 (Zero-Email Auth, TOTP & RBAC)
- [x] Full `tests/run.php` suite passes all auth, TOTP replay, rate-limit `429`, CSRF `403`, step-up `403`, and 8-role RBAC tests
- [x] Zero `mail()` or SMTP dependencies exist anywhere in `portal/`

---

## Phase 3: Institutional Governance Domain & Server-Rendered Web UI (`RQAT-9`, `RQAT-11`, `RQAT-12`)

### Task 7: Statutory permits, signatory, modality guardrails, and CHED fee/bond services (`RQAT-9`, `RQAT-11`, `RQAT-12`)

**Description:** Implement `InstitutionGovernanceService` (SEC, Campus Tenure, LGU Educational Occupancy Permit rejecting provisional letters, FSIC/Sanitary, and single BOT President signatory) and `ApplicationIntakeService` (GP/GR applications, Lead-vs.-Sibling Part I, `BLENDED`/`ODEL` modality guardrails, and `PHP 8k`/`15k`/`30k`/`100k` fee & bond deadline tracker).

**Acceptance criteria:**
- [x] Flags missing, expired, or provisional permits (hard-rejecting provisional LGU occupancy letters) as `STATUTORY_BLOCKER` and binds one BOT-certified President signatory.
- [x] Enforces `BLENDED <= 50%` online + onsite Lab/Shop/OJT + `>= 1 month` CHEDRO notice (`CMO 04 s. 2023`) and hard-blocks startup `GP` `ODEL` (`>= 51%`, `CMO 12 s. 2025`) lacking residential `GR`/`COPC`.
- [x] Tracks `PHP 8,000` application fee, `PHP 15,000`/`30,000` inspection fee, `PHP 100,000` School Bond coverage, and hard deadlines feeding Gate 4 hold readiness.

**Verification:**
- [x] Tests pass: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php --filter GovernanceIntakeTest`
- [x] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`

**Dependencies:** Task 3, Task 6

**Files likely touched:**
- `portal/src/Domain/InstitutionGovernanceService.php`
- `portal/src/Domain/ApplicationIntakeService.php`
- `portal/tests/Integration/GovernanceIntakeTest.php`
- `portal/tests/run.php`

**Estimated scope:** Medium (4 files)

---

### Task 8: Server-rendered Auth, TOTP QR activation, step-up, and recovery UI (`RQAT-41`–`RQAT-43`)

**Description:** Build the front controller (`public/index.php`), offline institutional CSS/JS assets (`app.css`, `app.js`), `LayoutView`, and `AuthController` serving `/activate` (inline SVG QR + Base32 + recovery codes), `/login`, `/step-up`, `/recover`, and `/logout`.

**Acceptance criteria:**
- [ ] Delivers working `/activate` (inline SVG QR + manual Base32 + one-time recovery codes), `/login`, `/step-up`, `/recover`, and `/logout` flows.
- [ ] Auto-escapes all output under `CSP: default-src 'self'` with zero external CDN/QR requests and zero `unsafe-eval`.
- [ ] Displays zero external quality-standard or clause wording across all templates and assets.

**Verification:**
- [ ] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`
- [ ] Manual/smoke check: Start `php -S 127.0.0.1:8080 -t c:\2026RQAT\portal\public` and verify `/login` and `/api/health.php` headers

**Dependencies:** Task 6

**Files likely touched:**
- `portal/public/index.php`
- `portal/public/assets/app.css`
- `portal/public/assets/app.js`
- `portal/src/Http/LayoutView.php`
- `portal/src/Http/AuthController.php`

**Estimated scope:** Medium (5 files)

---

### Task 9: Roster, statutory profile, and application/fee UI plus live HTTP end-to-end verification (`RQAT-9`–`RQAT-12`)

**Description:** Implement `RosterAdminController` (`/roster` dual-hat matrix + step-up one-time invite/reset/deactivation controls) and `GovernanceController` (`/institution` permits/signatory and `/applications` 7-PSG modality & fee/bond dashboard), wired into `index.php` and verified by `HttpEndToEndTest.php` against a live `php -S` server.

**Acceptance criteria:**
- [ ] Renders role-guarded `/roster`, `/institution`, and `/applications` screens with step-up enforcement on admin mutations and copyable one-time invite/reset codes.
- [ ] `HttpEndToEndTest.php` exercises live HTTP `/api/health.php`, activation, TOTP login, CSRF/RBAC `403`s, step-up invite issuance, and startup-GP `ODEL` block.
- [ ] `check-fast.ps1`, `migrate.php --env=test`, `tests/run.php`, and per-file `rqat_engine.py audit` all exit `0`.

**Verification:**
- [ ] Full suite: `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php`
- [ ] Gate check: `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1`

**Dependencies:** Task 7, Task 8

**Files likely touched:**
- `portal/src/Http/RosterAdminController.php`
- `portal/src/Http/GovernanceController.php`
- `portal/public/index.php`
- `portal/tests/Integration/HttpEndToEndTest.php`
- `portal/tests/run.php`

**Estimated scope:** Medium (5 files)

---

### Checkpoint: After Tasks 7–9 (Module 1 Complete & Verified)
- [ ] `D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php` passes 100% of unit, integration, and live HTTP E2E tests
- [ ] `powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1` passes with `0` findings
- [ ] `CONSTRAINTS.md` Measured ratchet updated with Task 1–9 baseline test and assertion counts
