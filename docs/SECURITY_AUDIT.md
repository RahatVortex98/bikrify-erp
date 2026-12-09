# Security Audit — Bikrify ERP (Phase 10)

Date: 2026-12-09. Method: code inspection of auth, tenancy,
entitlement, and file-delivery paths; targeted automated tests
(`tests/Feature/SecurityHardeningTest.php`, 9 tests, 37 assertions;
`tests/Feature/TenantIsolationTest.php`,
`tests/Feature/SalesSecurityTest.php`,
`tests/Feature/PurchaseSecurityTest.php`,
`tests/Feature/InventorySecurityTest.php` in the full suite); real
HTTP responses from `php artisan serve` against MySQL. This is a
review, not a penetration test and not a security clearance: no
external pentest, no dependency-vulnerability scan, and no production
traffic were available in the sandbox.

Severity scale: Critical = exploitable data breach or loss;
High = account takeover, lockout, or cross-tenant access possible
without unusual preconditions; Medium = hardening gap with a
compensating control or unusual preconditions; Low = defence-in-depth.

## Findings fixed in Phase 10

| # | Severity | Finding | Fix + evidence |
|---|---|---|---|
| S1 | High | **No password reset or password change existed.** A user who forgot a password had no recovery path at all (only login, register, invitation accept, email verification). | Standard Laravel reset flow built: `PasswordResetLinkController` + `NewPasswordController`, throttled routes, 60-minute broker tokens, non-enumerating responses, `Password::min(8)` matching registration. `tests/Feature/PasswordResetTest.php`, 5 tests. **Mail delivery still unconfigured** (`MAIL_MAILER=log`); reset emails reach the log until real mail is configured — see § Open items. |
| S2 | Medium | **Upload validation missing.** Prescription attachments, HR documents, and expense attachments accepted arbitrary contents with no size or type check at any layer. Downloads were already safe (private disk, octet-stream, `attachment` disposition, sanitized filenames). | Service-layer 5 MiB caps on all three paths; prescription type allowlist (`pdf/jpg/jpeg/png`) + Livewire rule in `PrescriptionManager`. Tests in `SecurityHardeningTest` (oversized + `.exe` rejected, valid PDF accepted). HR/expense type allowlists intentionally not imposed (contracts/receipts vary); recorded as an open decision below. |
| S3 | Low | **Security headers absent.** Responses carried no `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, or `Permissions-Policy`. | `SecurityHeaders` middleware on the web group; HSTS only over HTTPS. Verified in tests and in real HTTP responses (`/`, `/login` returned 200 with all four headers). |
| S4 | Low | **Download filename injection.** Filenames from user-controlled names were reflected into `Content-Disposition` without full sanitization. | `safeFileName()` (basename + quote/CR/LF/slash stripping) in pharmacy, HR, and accounting-export download controllers. Tests cover quote, CRLF, path-traversal, and backslash payloads. |

## Reviewed and holding (no change required)

- **Tenant isolation.** `TenantContext` resolves only from the
  authenticated user, never from client input; `TenantScope` +
  `BelongsToTenant` auto-scope and auto-fill `tenant_id`;
  `ResolveTenant` clears context for platform admins/guests.
  Cross-tenant tests cover URL/ID access, exports, reports, and
  downloads. The integrity check
  (`bikrify:integrity-check`) includes a cross-tenant stock-movement
  check: 0 failures on populated verification data.
- **Branch authorization.** `BranchAccess` throws for unknown or
  other-tenant branches/warehouses; staff see only assigned branches;
  enforced on inventory, sales, purchases, HR, pharmacy, and
  manufacturing paths. Existing branch-isolation tests pass.
- **Entitlements.** `EnsureEntitled` returns 403 for disabled
  modules/features at the route layer; services re-check via
  `EntitlementService`. Verified for accounting/pharmacy/production
  URL blocking and suspension/reactivation in
  `SaasLifecycleVerificationTest`; disabling an entitlement blocks
  access without destroying tenant data.
- **Super Admin boundary.** `is_platform_admin=true` is set only in
  the `bikrify:create-super-admin` artisan command; no registration,
  invitation, or profile path sets it (verified by code search).
  `EnsurePlatformAdmin` gates all platform routes.
- **Private files.** `local` disk root is `storage/app/private`;
  product images, prescriptions, HR documents, and expense
  attachments are served only through controllers that check tenant
  ownership (and branch/permission where applicable). No guessable
  public URLs exist for private files.
- **Rate limiting.** Login `throttle:5,1`; invitation accept
  `throttle:5,1`; verification send `throttle:3,1`; password reset
  request/update `throttle:5,1`. Registration POST has **no**
  throttle — see open items.
- **CSRF / XSS / SQLi.** Web routes use Laravel's CSRF middleware;
  no raw `{!! !!}` Blade output exists in views; raw SQL uses
  parameter binding or fixed expressions (verified by scan). No
  dedicated CSRF-attack test was run — see open items.
- **Sessions.** Database driver, 120-minute lifetime, `http_only`,
  `same_site=lax`, `SESSION_SECURE_COOKIE` env-controlled (must be
  `true` in production — see `docs/DEPLOYMENT.md`).
- **Audit logging.** `AuditService` logs actor/action/before/after
  without passwords or tokens. No `Log::` calls with sensitive data
  were found in app code; queue-failure logs reviewed during
  verification contained stack traces but no secrets.
- **Password storage.** `Hash::make` (bcrypt) via registration and
  reset flows; passwords are never stored or logged in plaintext.
  Invitation passwords are user-created, never emailed.

## Open items (not verified / to decide before launch)

| # | Severity | Item |
|---|---|---|
| O1 | Medium | **No Content-Security-Policy header.** The baseline headers in S3 do not include CSP. Adding one needs per-page testing (Livewire/Alpine inline handlers) and was not attempted in this phase. |
| O2 | Low | **`X-Powered-By: PHP/8.3.6` is exposed** by the built-in server. Production PHP-FPM must set `expose_php=Off`; not verified on a production host (no production host exists yet). |
| O3 | Medium | **Registration POST is unthrottled.** Add `throttle` matching login before public launch to bound account-creation abuse. |
| O4 | Medium | **No dedicated CSRF/IDOR attack tests** beyond the existing authorization test coverage. The coverage is broad (tenant/branch/payslip/prescription/journal isolation tests) but no test submits a forged CSRF token or a tampered IDOR matrix as an attacker would. |
| O5 | Low | **HR/expense upload type allowlists** not imposed (see S2). Decide with the founder whether contracts/receipts need formats beyond PDF/images. |
| O6 | Medium | **Mail is unconfigured** (`MAIL_MAILER=log`). Invitation, verification, and now password-reset emails go to the log. Real SMTP configuration is a founder setup step before launch; delivery was not verified end-to-end. |
| O7 | Low | **No dependency vulnerability scan** was run in this phase (no Composer audit against a live advisory database in the sandbox). Run `composer audit` on the production host / CI before launch. |

## Password reset scope note

The reset flow built in S1 uses Laravel's standard broker with the
existing `password_reset_tokens` table (60-minute expiry, 60-second
resend throttle). Resetting rotates `remember_token`, so other
sessions' "remember me" cookies stop working; active sessions are
not forcibly revoked (Laravel default). There is still no
in-app "change password" form for logged-in users; that remains a
small follow-up, not a launch blocker, now that recovery exists.
