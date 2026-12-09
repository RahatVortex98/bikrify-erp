# Bikrify ERP — Documentation Index

Start here. Each document states its own status and limits; read
the status note before relying on a document.

## Product documentation and launch preparation (current stage)

| Document | Audience | What it is |
|---|---|---|
| [DEVELOPER_HANDBOOK.md](DEVELOPER_HANDBOOK.md) | Developers joining or maintaining the project | Technical manual: installation, architecture, tenancy, services, workflows, testing, debugging, backup/restore, limitations. 40 chapters. Verified against the codebase at Phase 10 HEAD `aec4cf1` |
| [CUSTOMER_USER_MANUAL.md](CUSTOMER_USER_MANUAL.md) | Business owners, managers, cashiers, staff | Practical step-by-step guide in plain English: setup, stock, buying, selling, money, staff, pharmacy, manufacturing, subscriptions, troubleshooting. 36 chapters. Screenshots are marked placeholders with exact capture instructions |
| [BIKRIFY_LAUNCH_VIDEO_CONTENT.md](BIKRIFY_LAUNCH_VIDEO_CONTENT.md) | Founder, marketing, video production | Launch video package: 60–90s brand film, 2–3 min product demo, 10 feature shorts, 7-day campaign, announcements, demo outline. All screen content must be real recordings; no fabricated claims |

## Architecture and product specification

| Document | What it is |
|---|---|
| [ARCHITECTURE.md](ARCHITECTURE.md) | System architecture, module map, tenancy and entitlement design |
| [ER_DIAGRAM.md](ER_DIAGRAM.md) | Entity-relationship diagram and table reference |
| [ACCOUNTING.md](ACCOUNTING.md) | Double-entry accounting design, chart, mappings, fiscal years, reconciliation rules |
| [HR_PAYROLL.md](HR_PAYROLL.md) | HR and payroll design |
| [PHARMACY.md](PHARMACY.md) | Pharmacy design: batches, prescriptions, dispensing, recalls |
| [MANUFACTURING.md](MANUFACTURING.md) | Manufacturing design: BOM, plans, orders, costing, quality, rework |
| [SEED_DATA.md](SEED_DATA.md) | Seeded plans, industry profiles, modules, features, permissions |

## Production readiness (Phase 10 verification — read before any launch decision)

| Document | What it is |
|---|---|
| [PRODUCTION_READINESS.md](PRODUCTION_READINESS.md) | Master status: VERIFIED / FAILED / NOT VERIFIED per criterion, defect register, outstanding founder decisions. **Production readiness is NOT declared** |
| [MYSQL8_VERIFICATION.md](MYSQL8_VERIFICATION.md) | Real MySQL 8.0.46 verification: migrations, schema audit, full suite |
| [CONCURRENCY_TESTING.md](CONCURRENCY_TESTING.md) | Genuine two-process concurrency races and defects fixed |
| [SECURITY_AUDIT.md](SECURITY_AUDIT.md) | Security review findings, controls checked, open items O1–O7. Not a clearance or penetration test |
| [BACKUP_RESTORE.md](BACKUP_RESTORE.md) | Encrypted backup and genuine restore evidence; off-server transfer not verified |
| [DEPLOYMENT.md](DEPLOYMENT.md) | Deployment procedure, server requirements, rollback. Staging proof not yet done |
| [RELEASE_CHECKLIST.md](RELEASE_CHECKLIST.md) | Pre-launch gates: mail, staging, backups, monitoring, founder decisions |
| [PRODUCTION.md](PRODUCTION.md) | Phase 1 deployment draft — **superseded** by `DEPLOYMENT.md` + `RELEASE_CHECKLIST.md`. Kept for history only |

## Phase verification reports

One report per build phase, plus focused reviews. These are the
evidence trail for what was built, tested, and accepted:

`VERIFICATION_PHASE1.md` … `VERIFICATION_PHASE9.md`,
`VERIFICATION_PHASE6_REVIEW.md` (accounting corrections),
`VERIFICATION_PHASE9_ACCOUNTING_REVIEW.md` (manufacturing costing
and rework review).

## Rules for all documentation

1. Describe the code as it is. Do not invent classes, commands,
   routes, tables, or features.
2. Mark unverified items clearly. Never present SQLite results,
   static inspection, or seeded catalogue rows as proof of a
   capability.
3. Never claim payment-gateway operation, or legal, VAT, NBR,
   Mushak, pharmacy, or statutory payroll compliance, without
   independent validation.
4. Never expose passwords, tokens, secrets, or real customer data
   in any document.
5. When code changes, update the affected documents in the same
   change, and commit documentation separately from code.
