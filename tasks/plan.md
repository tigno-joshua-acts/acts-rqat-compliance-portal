# Implementation Plan: ACTS RQAT Compliance Portal — Module 1 (`epic-1-governance-auth`)

Source spec: `c:\2026RQAT\portal\spec\SPEC-epic-1-governance-auth.md` | Quality contract: `c:\2026RQAT\portal\CONSTRAINTS.md` | Jira Epic: `RQAT-1` (`RQAT-9`–`RQAT-12`, `RQAT-41`–`RQAT-43`)

---

## Overview

Module 1 (`epic-1-governance-auth`) establishes the standalone Native PHP `8.2.12` + MySQL `utf8mb4` (`actscolleges_rqat_*`) foundation for the **ACTS RQAT Compliance Portal**. It delivers zero-email invite-only account activation, Argon2id password authentication, mandatory RFC 6238 TOTP two-factor authentication with offline SVG QR rendering and single-use recovery codes, 5-minute TOTP step-up verification, hardened server-side sessions and 8-role RBAC guards, the 18-officer / 12-PIC dual-hat committee matrix, statutory permits and President signatory verification, GP/GR program intake with Blended/ODeL modality guardrails, and CHED fee/bond/deadline tracking.

---

## Dependency Graph & Architecture Decisions

```text
Task 1: Fast Quality Gate, Bootstrap & /api/health.php
  │
  ▼
Task 2: Idempotent Migration Runner & 14-Table Epic 1 Schema
  ├───────────────────────────────────────────┐
  ▼                                           ▼
Task 3: Roster, Dual-Hat Matrix & Seed    Task 4: AES-256-GCM, RFC 6238 TOTP & Offline SVG QR
  │   (RQAT-10)                               │   (RQAT-42)
  └───────────────────┬───────────────────────┘
                      ▼
Task 5: Zero-Email Activation, Argon2id Login, Rate Limiter & Recovery (RQAT-41)
                      │
                      ▼
Task 6: Hardened Sessions, CSRF, 5-Min Step-Up & Server-Side RBAC (RQAT-43)
  ├───────────────────────────────────────────┐
  ▼                                           ▼
Task 7: Permits, Modality & Fee/Bond      Task 8: Auth, TOTP QR, Step-Up & Recovery Web UI
  │   Domain Services (RQAT-9,11,12)          │   (RQAT-41–RQAT-43)
  └───────────────────┬───────────────────────┘
                      ▼
Task 9: Roster, Institution & Application/Fee UI + Live HTTP E2E Suite (RQAT-9–RQAT-12)
```

### Key Architecture Decisions
- **Pure-PHP Offline SVG QR (`QrSvgRenderer.php`):** Generates TOTP `otpauth://` QR codes locally on the server so secrets never leave the server to third-party image APIs and `Content-Security-Policy: default-src 'self'` remains unbroken.
- **Defense-in-Depth Cryptography:** Passwords and 8 single-use recovery codes use `PASSWORD_ARGON2ID`; TOTP Base32 secrets are encrypted at rest with `openssl_encrypt(..., 'aes-256-gcm', ...)`; activation/reset/session tokens store `SHA-256` digests only.
- **Atomic TOTP Replay Prevention:** `TotpService` verifies against a `±1` 30-second window and atomically updates `last_used_time_slice` in `auth_totp_secrets` so any reused code in the same slice is rejected.
- **Isolated Test Database (`actscolleges_rqat_test`):** Automated integration and live HTTP tests migrate and reset `actscolleges_rqat_test` per run, leaving `actscolleges_rqat_dev` and existing `actscolleges_*` schemas untouched.
- **Parallelization:** Tasks `1–6` form the sequential security/DB spine; once Task `6` completes, Task `7` (domain services) and Task `8` (Auth/TOTP web UI) can be built independently before converging in Task `9`.

---

## Task List

### Phase 1: Foundation, Migrations & Dual-Hat Roster (`RQAT-10`)
- [x] Task 1: Fast quality gate, env/PDO bootstrap, and zero-leak health probe
- [x] Task 2: Idempotent migration runner and Epic 1 MySQL schema
- [x] Task 3: Multi-institute roster, dual-hat matrix, and bootstrap admin seeder (`RQAT-10`)

### Checkpoint: Foundation & Roster
- [x] `check-fast.ps1` fails on deliberate violation and passes on clean control; `migrate.php --env=test` and Tasks 1–3 tests pass

### Phase 2: Zero-Email Auth, Mandatory RFC 6238 TOTP & Server-Side RBAC (`RQAT-41`, `RQAT-42`, `RQAT-43`)
- [x] Task 4: RFC 6238 TOTP engine, AES-256-GCM crypto, and offline SVG QR renderer (`RQAT-42`)
- [x] Task 5: Zero-email invite activation, Argon2id login, rate limiter, and password recovery (`RQAT-41`)
- [x] Task 6: Hardened sessions, CSRF, 5-minute step-up, and server-side RBAC guards (`RQAT-43`)

### Checkpoint: Zero-Email Auth, TOTP & RBAC
- [x] Full auth, TOTP replay, rate-limit `429`, CSRF `403`, step-up `403`, and 8-role RBAC tests pass against `actscolleges_rqat_test`

### Phase 3: Institutional Governance Domain & Server-Rendered Web UI (`RQAT-9`, `RQAT-11`, `RQAT-12`)
- [x] Task 7: Statutory permits, signatory, modality guardrails, and CHED fee/bond services (`RQAT-9`, `RQAT-11`, `RQAT-12`)
- [x] Task 8: Server-rendered Auth, TOTP QR activation, step-up, and recovery UI (`RQAT-41`–`RQAT-43`)
- [ ] Task 9: Roster, statutory profile, and application/fee UI plus live HTTP end-to-end verification (`RQAT-9`–`RQAT-12`)

### Checkpoint: Complete (Module 1)
- [ ] All 9 tasks verified, `check-fast.ps1` + `migrate.php --env=test` + `tests/run.php` + live HTTP E2E pass, and all Module 1 acceptance criteria met

---

## Risks and Mitigations

| Risk | Impact | Mitigation |
|---|---|---|
| TOTP clock drift or code replay | High | `±1` 30-second window tolerance paired with atomic `last_used_time_slice` update rejecting reuse |
| Personal `login_id` enumeration or brute force | High | Identical generic auth error messages plus MySQL `auth_rate_limits` (`<= 10` failures / 15 min -> `429`) |
| Officer turnover breaking Gate 1–5 audit history | Medium | Deactivation revokes `auth_sessions` and tokens without deleting `officers` rows or historical links |
| Silent-QA or metadata hygiene regression | High | `check-fast.ps1` runs `rqat_engine.py audit --path <file>` on every non-ignored file in `portal/` after every edit |

## Open Questions

None — all Epic 1 design questions resolved.
