# Verification — Phase 2 (2026-12-09)

## Tests — actual command and output

Command: `php artisan test`
Result: **46 passed (211 assertions)** — 16 Phase 1 tests (58 assertions after
the verification-enforcement update) + 30 new Phase 2 tests:
PackageManagement (5), AgreementAndEntitlement (3), OnboardingWizard (4),
IndustryAndHybrid (5), SubscriptionChange (6), AuditAndInvitation (7).

## Tenant-isolation checks added in Phase 2 (all tested)

- Every new `{id}` route is scoped: change-request cancellation, warehouse
  creation, branch assignments and invitation cancellation resolve records
  through the context tenant (`where('tenant_id', $tenant->id)->findOrFail`),
  so a foreign ID returns 404. Cross-tenant cancel attempt is tested.
- Billing history renders only the context tenant's payments/histories/
  change requests (tested with a foreign payment reference that must not appear).
- Wizard-created products/customers/suppliers carry the context tenant only
  (tested against a second tenant in the same database).
- Invitations: tokens stored as SHA-256 hashes, plain token shown once;
  acceptance requires the invited email, expires in 7 days, single-use,
  and creates the user only in the invitation's tenant (tested, including
  wrong-email and expired-token rejection and the user-limit guard).
- Logo uploads: validated as images (PNG/JPG/WebP, ≤2 MB), stored under
  `storage/app/private/tenants/{tenant_id}/` (no public symlink), served only
  through a controller that checks the resolved tenant / platform admin.
- Branch assignments: foreign branch IDs are filtered out before saving
  (tested); owners cannot suspend themselves or change their own assignments.
- Admin routes remain behind `platform.admin`; tenant users get 403 on
  package, entitlement and audit-log pages (tested).
- Audit logs record actor/tenant/record/before/after + IP/UA and never
  contain passwords or tokens (asserted in tests for profile updates).

## Fixes to Phase 1 findings

- Payment submission moved out of `subscription.usable` — expired tenants can
  pay (regression test posts as an expired, verified tenant).
- `verified` middleware enforced on the tenant app (dashboard, onboarding,
  settings, billing history, plan change). Billing notice/payment remain
  reachable without verification so tenants can always pay.
- TenantContext fallback in the onboarding wizard: the component resolves
  the tenant from the authenticated user when middleware has not run
  (e.g. Livewire requests); never from request input.
- Demo requests now persisted (`demo_requests`) and reviewable by Super Admin.

## Remaining known gaps (not claimed as verified)

- Branch-level read enforcement: assignments + `accessibleBranchIds()` exist,
  but no branch-scoped reads exist yet to enforce them on. Phase 3 must filter
  sales/POS by this list.
- Live MySQL 8 verification: still not performed (no server in sandbox).
  Migrations use only MySQL-8-compatible constructs (see VERIFICATION_PHASE1.md).
- Invitation emails are not sent (mail not configured); links are shown once.
- No payment gateway is operational; manual verification only.
