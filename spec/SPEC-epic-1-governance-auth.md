# Spec: `epic-1-governance-auth` (ACTS RQAT Compliance Portal — V1)

- **Module ID:** `epic-1-governance-auth` ([capability-map.md](file:///c:/2026RQAT/portal/spec/capability-map.md))
- **Jira Epic:** `RQAT-1` (`RQAT-9`, `RQAT-10`, `RQAT-11`, `RQAT-12`, `RQAT-41`, `RQAT-42`, `RQAT-43`)
- **Governing Basis:** CHED MORPHE (`CMO No. 40, s. 2008`), Institutional Quality Assurance (`CMO No. 46, s. 2012 / IQAA`), `CMO No. 04, s. 2023`, `CMO No. 12, s. 2025`, and applicable Program PSGs.

---

## Assumptions

ASSUMPTIONS I'M MAKING:
1. **Runtime & Database Isolation (Option B):** The portal runs on native PHP `8.2.12` (`D:\xampp\php\php.exe` locally; Hostinger KVM 8 in staging/prod) with dedicated single-owner MySQL/MariaDB schemas (`actscolleges_rqat_dev`, `actscolleges_rqat_test`, `actscolleges_rqat_tst`, `actscolleges_rqat_prod`, `utf8mb4` / `utf8mb4_unicode_ci`), loading secrets from `~/secrets/rqat/.env.{dev,tst,prod}` with untracked `portal/.env` local fallback (`SCRUM-516`).
2. **Zero Outbound Emails:** There is no operational Google Workspace SSO and zero SMTP/outbound email dispatch. `login_id` stores an officer's personal email string or username purely as a login identifier; account onboarding and admin-assisted resets use copyable one-time codes displayed once in the admin UI.
3. **Offline-Safe TOTP QR & Strict CSP:** TOTP enrollment renders a local server-side SVG QR code (no external QR image APIs so TOTP secrets never leave the server) under `Content-Security-Policy: default-src 'self'`, with zero-eval Vanilla ES modules and local institutional CSS.
4. **ACTS Baseline Seed Data:** Initial migration/seed pre-populates ACTS Colleges' institutional profile, `IICT` and `IMPS` institutes, 7 PSG program codes (`BSCS`, `BSIS`, `BSEMC`, `BSTM`, `BSNEd`, `BSOA`, `BPA`), and the 18-officer / 12-PIC dual-hat committee directory from [acts_profile.json](file:///c:/2026RQAT/.agents/skills/ched-rqat-baseline/references/acts_profile.json) and [psg_catalog.json](file:///c:/2026RQAT/.agents/skills/ched-rqat-baseline/references/psg_catalog.json), with only 1 bootstrap `MIS_ADMIN` activation flow on first setup.
-> Correct me now or I'll proceed with these.

---

## Objective

Establish the foundational identity, security, institutional governance, and application intake layer for the **ACTS RQAT Compliance Portal** so that:
1. Only pre-registered institutional officers can activate accounts without email/SMTP, authenticate with Argon2id + mandatory RFC 6238 TOTP, and operate within strict server-side RBAC boundaries (`RQAT-41`, `RQAT-42`, `RQAT-43`).
2. The 18-person / 12-PIC dual-hat committee matrix (`RQAT-10`), statutory corporate/campus permits and single President signatory (`RQAT-9`), GP/GR program applications with Blended/ODeL modality guardrails (`RQAT-11`), and CHED fee/bond/deadline tracking (`RQAT-12`) are persisted as verified system-of-record data before downstream evaluation modules run.

---

## Scope & Functional Requirements

### 1. Zero-Email Provisioning & Login (`RQAT-41`)
- **Invite-Only Onboarding:** Public self-registration is disabled. `MIS_ADMIN` or `SECRETARIAT` (with active TOTP step-up) generates a single-use, 48-hour activation token bound to an existing `officers.officer_id` and `login_id`. Only the `SHA-256` hash is stored in `auth_activation_tokens`; the plaintext code and copyable `/activate?token=...` URL are displayed once to the admin for direct handoff.
- **Credential Verification:** Passwords must meet minimum length (`>= 12` chars) and are hashed with `password_hash($password, PASSWORD_ARGON2ID)`. Login responses are generic (`Invalid credentials or verification code`) to prevent `login_id` enumeration.
- **Rate Limiting:** `auth_rate_limits` enforces `<= 10` failed attempts per 15-minute window keyed by normalized `login_id` and client IP, returning HTTP `429` with `Retry-After` on breach.
- **Zero-Email Password Recovery:**
  - *Self-service:* Officer provides `login_id` + valid current RFC 6238 TOTP code + 1 unused Recovery Backup Code to set a new password (revoking all existing sessions).
  - *Admin-assisted:* `MIS_ADMIN` with fresh TOTP step-up issues a single-use 15-minute reset code (`auth_activation_tokens` with `purpose = 'RESET'`), handed directly to the officer.
- **Deactivation & Handover:** Deactivating an officer or reassigning a `login_id` immediately revokes all `auth_sessions` and unconsumed tokens while preserving immutable `officers` rows and historical Gate 1–5 audit references.

### 2. Mandatory RFC 6238 TOTP & Step-Up Sign-Off (`RQAT-42`)
- **Enrollment:** During `/activate`, the server generates a 160-bit (`20`-byte) `random_bytes(20)` secret, Base32-encodes it, encrypts it at rest with `openssl_encrypt(..., 'aes-256-gcm', ...)`, and displays a local server-rendered SVG QR (`otpauth://totp/ACTS%20RQAT:<login_id>?secret=...&issuer=ACTS%20RQAT`) plus manual Base32 secret. Activation cannot complete until the officer verifies a live 6-digit TOTP code.
- **Backup Codes & Replay Guard:** Completing enrollment generates 8 single-use 10-character recovery codes (`password_hash(..., PASSWORD_ARGON2ID)`), displayed once. TOTP verification checks `30s` step with `±1` window and updates `last_used_time_slice` atomically so a code can never be replayed within the same window.
- **Step-Up Elevation:** High-impact governance actions (`POST /api/admin/invites`, `POST /api/admin/reset-code`, `POST /api/admin/totp-reset`, `PUT /api/roster/officers/{id}/roles`, `PUT /api/institution/signatory`, and downstream Gate 4 clearance) require `step_up_verified_at` within the last `5` minutes; otherwise the API returns `403 STEP_UP_REQUIRED`.

### 3. Standalone Sessions, Security Headers & Server-Side RBAC (`RQAT-43`)
- **Session Cookies:** Server-side `auth_sessions` stores `SHA-256(session_token)`, `officer_id`, `csrf_token`, `idle_expires_at` (`+30 min` sliding), `abs_expires_at` (`+8 hr` hard cap), `step_up_verified_at`, and `revoked_at`. Cookie flags: `HttpOnly`, `SameSite=Lax`, `Path=/`, `Secure` when HTTPS.
- **CSRF & Headers:** Every state-changing request (`POST`, `PUT`, `PATCH`, `DELETE`) validates `X-CSRF-Token` / `_csrf` via `hash_equals`. Every response sends `Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, and `Referrer-Policy: strict-origin-when-cross-origin`.
- **RBAC Guard Matrix:** Every protected route and API endpoint derives identity solely from the verified `auth_sessions` row (rejecting any client-supplied `officer_id` / `author_id` override):
  - `MIS_ADMIN`: Account provisioning, reset/TOTP device reset, health/audit log view.
  - `CHAIRPERSON` (VPAA / IQAA): Institution/roster management, Gate 4 oversight, read all modules.
  - `CO_CHAIR_DEAN` / `LINE_VP`: Institute applications, roster assignment within scope, Gate 3 review.
  - `SECRETARIAT`: Roster/PIC mapping, payment/bond & deadline tracking, Gate 2 QC.
  - `PIC`: View assigned applications/deliverables, read institution/roster reference.
  - `PRESIDENT_BOT`: Statutory signatory view, Gate 5 oversight.
  - `MOCK_EVALUATOR_READONLY`: Time-bounded read-only access to Part I/II & staging views; all mutations return `403`.
- **Zero-Leak Health Endpoint:** `GET /api/health.php` returns `{ "status": "ok" }` (or generic `503` on DB failure) with zero credentials, hostnames, or stack traces.

### 4. Multi-Institute Roster & Dual-Hat Committee Matrix (`RQAT-10`)
- Manages `institutes` (`IICT`, `IMPS`), `officers` (full name, institutional title, status), `officer_roles` (`CHAIRPERSON`, `CO_CHAIR_DEAN`, `SECRETARIAT`, `LINE_VP`, `PIC`, `PRESIDENT_BOT`, `MIS_ADMIN`, `MOCK_EVALUATOR_READONLY`), 12 PIC deliverables mappings, and `dual_hat_conflict_keys` JSON (`["VPAA_SUPERVISED"]`, `["IICT_SECR"]`, `["IMPS_SECR"]`, `["IICT_COCHAIR", "MIS_HEAD"]`, `["IMPS_COCHAIR"]`, `["OSAS", "BSOA"]`, `["REGISTRAR", "NSTP"]`) exposed to the anti-self-review router.

### 5. Statutory Permits & Authorized Signatory Registry (`RQAT-9`)
- `institution_profile` stores SEC registration number, educational purpose verification flag, campus tenure (`TCT` or `LEASE_5YR` with `lease_expiry`), `educational_occupancy_cert_no` (rejecting provisional engineering/mayor letters), and single BOT-certified `authorized_president_signatory` + `board_sec_cert_ref`.
- `statutory_permits` tracks `SEC`, `TCT_OR_LEASE`, `LGU_EDUC_OCCUPANCY`, `FSIC`, and `SANITARY` with expiry dates and `STATUTORY_BLOCKER` status if missing, provisional, or expired.

### 6. Application Setup & Blended/ODeL Modality Guardrails (`RQAT-11`)
- `applications` stores `program_code` (from 7-PSG catalog or custom), `stage` (`GP`, `PRE_ISSUANCE`, `RENEWAL`, `GR`), `modality` (`ONSITE`, `BLENDED`, `ODEL`), `online_ratio` (`0..100`), `lead_application_id` (for Part I inheritance), `has_existing_residential_gr_or_copc`, `chedro_notice_date`, and `status` (`DRAFT`, `GATE_HOLD`, `READY_FOR_FILING`, `HELD_IN_ABEYANCE`, `GRANTED`).
- **Validation Rules:**
  - `ONSITE`: `online_ratio == 0`.
  - `BLENDED` (`CMO No. 04, s. 2023`): requires `1 <= online_ratio <= 50`, `lab_shop_ojt_onsite == true`, and `chedro_notice_date` at least 1 month before `target_opening_date` (or flags `CMO_DEFICIENCY`).
  - `ODEL` (`CMO No. 12, s. 2025`): requires `online_ratio >= 51` AND `has_existing_residential_gr_or_copc == true`; hard-blocks `GP` startup applications lacking residential `GR`/`COPC` (`STATUTORY_BLOCKER`).

### 7. CHED Payment, School Bond & Deadline Gate Tracker (`RQAT-12`)
- `application_payments_bonds` tracks `APPLICATION_FEE` (`PHP 8,000`), `INSPECTION_FEE` (`PHP 15,000` PSG / `PHP 30,000` Non-PSG), and `SCHOOL_BOND` (`PHP 100,000` coverage across simultaneous programs), storing Official Receipt numbers, CHEDRO written bond-coverage confirmations, and hard payment/filing deadlines feeding Gate 4 readiness.

---

## Tech Stack

- **Backend:** Native PHP `8.2.12` (`declare(strict_types=1);`, PDO `mysql`, `PASSWORD_ARGON2ID`, `openssl` AES-256-GCM, `hash_hmac` SHA-1 TOTP).
- **Database:** MySQL 8.0 / MariaDB 10.4+ (`utf8mb4` / `utf8mb4_unicode_ci`) in dedicated schema `actscolleges_rqat_{dev,test,tst,prod}`.
- **Frontend:** Server-rendered PHP templates + Vanilla ES Modules (`public/assets/app.js`) + local institutional CSS (`public/assets/app.css`).

## Commands

```powershell
# Fast syntax + floor + per-file zero-ISO hygiene check (< 5s)
powershell -ExecutionPolicy Bypass -File c:\2026RQAT\portal\scripts\check-fast.ps1

# Apply idempotent migrations to test DB
D:\xampp\php\php.exe c:\2026RQAT\portal\scripts\migrate.php --env=test

# Run full Epic 1 integration & security test suite against actscolleges_rqat_test
D:\xampp\php\php.exe c:\2026RQAT\portal\tests\run.php

# Run local dev server (PHP built-in server)
D:\xampp\php\php.exe -S 127.0.0.1:8080 -t c:\2026RQAT\portal\public
```

## Project Structure

```text
c:\2026RQAT\portal\
├── AGENTS.md
├── CONSTRAINTS.md
├── .env.example
├── public/
│   ├── index.php              # Front controller & security headers
│   ├── api/health.php         # Zero-leak health probe
│   └── assets/                # Local CSS & Vanilla JS (CSP 'self')
├── src/
│   ├── Config/                # Env loader (~/secrets/rqat/.env.* + local .env fallback) & PDO factory
│   ├── Security/              # Password, TOTP, AES-256-GCM crypto, SVG QR, Session, CSRF, RBAC, RateLimiter
│   ├── Domain/                # Roster, StatutoryPermits, ModalityGuard, PaymentsBonds
│   └── Http/                  # Controllers & views
├── sql/
│   └── migrations/            # Numbered idempotent SQL migrations (001_..., 002_...)
├── scripts/
│   ├── migrate.php            # SHA-256 checksum migration runner
│   └── check-fast.ps1         # Floor + php -l syntax gate
├── spec/
│   ├── capability-map.md
│   └── SPEC-epic-1-governance-auth.md
└── tests/
    ├── run.php                # Deterministic test harness (actscolleges_rqat_test)
    └── Integration/           # Auth, TOTP, RBAC, Roster, Permits, Modality, Payments tests
```

## Code Style

```php
<?php
declare(strict_types=1);

namespace App\Security;

use PDO;
use RuntimeException;

final class RbacGuard
{
    public static function requireRole(array $session, string ...$allowedRoles): void
    {
        $roles = $session['roles'] ?? [];
        foreach ($allowedRoles as $role) {
            if (in_array($role, $roles, true)) {
                return;
            }
        }
        throw new RuntimeException('Forbidden: insufficient role.', 403);
    }

    public static function requireFreshStepUp(array $session, int $maxAgeSeconds = 300): void
    {
        $verifiedAt = $session['step_up_verified_at'] ?? null;
        if (!is_int($verifiedAt) || (time() - $verifiedAt) > $maxAgeSeconds) {
            throw new RuntimeException('Step-up TOTP verification required.', 403);
        }
    }
}
```

## Testing Strategy

- **Automated Integration & Abuse-Case Suite (`portal/tests/run.php`):** Runs against isolated `actscolleges_rqat_test` (migrated & reset per run). Every slice tests happy paths plus abuse cases: public registration blocked, expired/reused activation code rejected, `> 10` failed logins trigger `429`, TOTP replay within same `30s` slice rejected, recovery code cannot be reused twice, missing CSRF returns `403`, missing step-up returns `403`, cross-role access returns `403`, client-supplied `officer_id` ignored, provisional LGU permit rejected, and startup `ODEL` GP hard-blocked.
- **DevSecOps & Hygiene Checks:** `check-fast.ps1` (`php -l` + floor checks) and `rqat_engine.py audit` run after every slice.

## Boundaries

- **Always do:** Use `declare(strict_types=1);`, PDO prepared statements (`ATTR_EMULATE_PREPARES => false`), `hash_equals` for token/CSRF checks, `CONSTRAINTS.md` fast checks, and `rqat_engine.py audit` before finishing any task.
- **Ask first:** Changing MySQL database names/ownership, adding Composer/npm packages, or modifying `CONSTRAINTS.md` thresholds.
- **Never do:** Add `mail()`/SMTP code, emit external quality-standard/clause wording, commit `.env` or secrets, weaken `CONSTRAINTS.md`, or touch reference folders outside `portal/`.

## Success Criteria

1. `migrate.php --env=test` applies cleanly and passes a repeat idempotency check with zero drift.
2. All 7 stories (`RQAT-9`–`RQAT-12`, `RQAT-41`–`RQAT-43`) pass end-to-end integration and abuse-case tests in `tests/run.php` with `0` failures.
3. Zero outbound email calls exist anywhere in `portal/`.
4. `check-fast.ps1` (including per-file `rqat_engine.py audit --path <file>` across `c:\2026RQAT\portal\`) exits `0` with `finding_count: 0`.

## Out of Scope (Deferred)

- Part I/II Evaluation Instrument checklist rows & Lead/Sibling inheritance UI (`RQAT-2` — `epic-2-ched-instrument`).
- Curriculum, OBTLP, Faculty, Library & Lab calculators (`RQAT-3`, `RQAT-4`).
- `.docx`/`.xlsx`/PDF Vault & 5-Gate workflow UI (`RQAT-5`, `RQAT-6` — deferred until Epic 1 ships).
- CAPA resubmission & GR longitudinal roadmap (`RQAT-7`, `RQAT-8`).

## Resolved Decisions

1. **Bootstrap Admin Provisioning:** `scripts/seed.php` prints a one-time 48h CLI activation token and `/activate?token=...` URL for `TIGNO, JOSHUA` (or configurable `BOOTSTRAP_ADMIN_LOGIN_ID`) whenever no active `MIS_ADMIN` credential exists, storing only `SHA-256(token)` in `auth_activation_tokens` so zero hardcoded default passwords exist anywhere.
2. **Standalone `actscolleges_rqat_*` Schema in Epic 1:** `actscolleges_rqat_*` operates standalone with its own seeded `institutes`, `officers`, and `applications` tables in Epic 1; optional read-only cross-DB lookups against `actscolleges_*` are deferred to Epic 4.
