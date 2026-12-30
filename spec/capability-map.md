# Capability Map: ACTS RQAT Compliance Portal — V1

| Module id | Jira Epic & Stories | Responsibility | Depends on |
|---|---|---|---|
| `epic-1-governance-auth` | `RQAT-1` (`RQAT-9`–`RQAT-12`, `RQAT-41`–`RQAT-43`) | Standalone zero-email auth + RFC 6238 TOTP, server-side RBAC, 18-officer / 12-PIC dual-hat roster, statutory permits & President signatory, GP/GR modality guardrails, and CHED fee/bond tracking. | — |
| `epic-2-ched-instrument` | `RQAT-2` (`RQAT-13`–`RQAT-16`) | Exact Part I (10 sections) & Part II (12 sections) CHED Evaluation Instrument engine, Lead-vs.-Sibling inheritance, 7-PSG catalog, 7 Statutory Blockers, and SAS/Practicum overlays. | `epic-1-governance-auth` |
| `epic-5-artifact-vault-hygiene` | `RQAT-5` (`RQAT-25`–`RQAT-28`) | 3-Class Artifact Registry (`LST-001`–`LST-003`), `FM-001`/`FM-002` `.docx` generation, Silent-QA & metadata hygiene gate, Read-Only PDF locking, and `OBSOLETE` archiving. | `epic-1-governance-auth` |
| `epic-3-curriculum-obe` | `RQAT-3` (`RQAT-17`–`RQAT-20`) | Comparative CHED-vs.-HEI curriculum builder, `1:1`/`1:3` contact-hour & room utilization calculator, 4-year OBTLP completeness tracker, and 6-deliverable OBE/ISA + IPR Manual builder. | `epic-2-ched-instrument` |
| `epic-4-quantitative-calculators` | `RQAT-4` (`RQAT-21`–`RQAT-24`) | Dean/Chair qualification & `3/5` or `10/12` recency verifier, disaggregated faculty quorum (`40%` FT, `60%` CS / `30%` MSCS), dual `24u/30h` load validator, and `CMO 22 s. 2021` library/GPU calculators. | `epic-2-ched-instrument` |
| `epic-6-committee-workflow` | `RQAT-6` (`RQAT-29`–`RQAT-32`) | 5-Gate Committee Review state machine, 4-rule Dual-Hat Anti-Self-Review cross-router, 1-Page Gate Clearance & Gate Hold, BOT ratification batching, and 90/60/30-day expiry alerts. | `epic-1-governance-auth`, `epic-5-artifact-vault-hygiene` |
| `epic-8-gr-roadmap` | `RQAT-8` (`RQAT-37`–`RQAT-40`) | Pre-Issuance commitment-to-contract gate, annual GP renewal & Year 2–4 rollout monitor, Year 3/4 GR conversion readiness gate, and CQI Closing-the-Loop & graduate tracer tracker. | `epic-2-ched-instrument` |
| `epic-7-capa-resubmission` | `RQAT-7` (`RQAT-33`–`RQAT-36`) | Post-RQAT evaluation finding ingestion, per-person PIC directives & Attachment A checklists, canonical Drive staging & link health checks, and Mock RQAT Walkthrough mode. | `epic-2-ched-instrument`, `epic-5-artifact-vault-hygiene`, `epic-6-committee-workflow` |

Build order: `epic-1-governance-auth` -> `epic-2-ched-instrument`, `epic-5-artifact-vault-hygiene` -> `epic-3-curriculum-obe`, `epic-4-quantitative-calculators`, `epic-6-committee-workflow`, `epic-8-gr-roadmap` -> `epic-7-capa-resubmission`
