# Testing inventory (Phase 15, Stage A)

This is the assessment made before any Phase 15 change. It was made by reading the code, the routes, the migrations, the
tests and the earlier phase documents. A passing test suite is not taken as proof that there are no vulnerabilities:
the security-sensitive paths below were also read directly.

## 1. Existing tests

90 Pest feature files, about 858 tests (the exact count is recorded with the full-suite run), on MySQL (MariaDB 10.4).
Counts per area (calls to `it()`/`test()`; two older class-style files are not counted here):

| Area | Files | Tests | Main subjects |
|---|---|---|---|
| Access | 10 | 111 | Sign-in, suspension, invitations (hash only, expiry, reuse, tampering, cross-school token), memberships, platform access, role assignment policy (Phase 10.1), school roles, tenant-role isolation, audit |
| Tenancy | 5 | 58 | Tenant resolution by host, fail-closed school scope, route isolation, database isolation, school context, storage paths and queued jobs |
| Platform | 8 | 90 | Schools, platform users, settings, support tickets, notification centre, activity log, analytics, platform security |
| Subscriptions | 9 | 78 | Trials, lifecycle (renewal, grace, expiry, suspension, cancellation), plan changes and proration, plans and prices, capacity and add-ons, SMS allowance, pages, security |
| Onboarding | 4 | 72 | Public registration, platform onboarding, onboarding wizard, school configuration |
| Finance | 8 | 60 | Fee set-up and invoicing, payments and allocations, reductions, independent approval, online fee payments, provider refunds, expenses and reports, authorization |
| People | 7 | 47 | Student records, guardians, staff identity, classes and subjects, import/export, notes and documents, capacity integration |
| Sms | 8 | 46 | Providers, sending and charging, segmentation, bulk SMS, wallet and allowances, delivery reports, security, list queries |
| Payments | 4 | 37 | Checkout, webhooks (signatures, duplicates, forged bodies, out-of-order events), fulfilment, billing administration |
| Academics | 5 | 33 | Attendance, examinations and results, promotion, timetable and calendar, HTTP access |
| Database / Schema | 6 | 33 | Schema, migrations re-run, school domains, profiles, calendar, seeders |
| Reports / Audit | 6 | 42 | Report workspace, permissions matrix, calculations, export integrity, school audit, audit protection |
| Portal / Communication | 6 | 32 | Parent, teacher and student portals, portal security, announcements, delivery and preferences, notification centre |
| Inventory / Storage | 2 | 18 | Catalogue, purchases, sales, adjustments, weighted average; storage quota |

Real concurrency was checked once before, with separate processes, for the last student-capacity seat (Phase 9).
Every other concurrency guarantee rests on row locks (`lockForUpdate` in 60 files), unique keys and sequential tests.

## 2. Critical functionality without direct tests

| Gap | Risk |
|---|---|
| Concurrent SMS wallet charges, stock deductions, duplicate webhook processing, refunds, approval decisions and storage-quota checks in **separate processes** | Overspending, double crediting or double approval under load |
| Session ID regeneration on sign-in (session fixation) | Hijacking through a planted session id |
| CSRF protection wiring (Laravel skips the check during tests, so it is never exercised) | A route group added without the web middleware |
| Response security headers | Clickjacking, MIME sniffing |
| A route-level authorization inventory (every school and platform route either carries `can:` or authorizes in its controller) | A new route added without a check |
| A structural check that every table with `school_id` has a model under the fail-closed school scope | A new model added without tenant scoping |
| A structural check that every queued job working on school data restores the school context | Work done in the wrong school, or with no school |
| Account enumeration through password reset | Learning which addresses have accounts |

## 3. Security-sensitive paths (read directly in Phase 15)

| Path | Where | Finding |
|---|---|---|
| Sign-in, sign-out, password reset | Fortify, `FortifyServiceProvider`, `EnsureAccountIsActive`, `RecordSuccessfulLogin` | Sign-in failures are generic; suspended accounts are refused and signed out; throttled (5 per minute per address and IP). **Password reset says whether an address has an account, and its form has no per-IP limit.** |
| Invitations | `InvitationService`, `InvitationAcceptanceController` | SHA-256 hash only; expiry, revocation, single use, email match, school match; throttled |
| Tenant resolution and context | `ResolveSchoolTenant`, `SchoolContext`, `SchoolScope`, trusted hosts | Host-based, fail-closed scope; 93 of 103 `school_id` tables have scoped models; the other ten are platform tables, Spatie's team tables, a pivot and notifications (filtered by school in `NotificationCenter`) |
| Permissions | Spatie teams, `User::hasPermissionTo` context guard, route `can:` middleware | All 517 school, platform and portal routes but 24 carry `can:`; the 24 authorize in their controllers (finance discounts, scholarships, attachments, student lookup, report cards, suppliers) or are the user's own account, notifications and announcement inbox |
| Webhooks | `PaymentWebhookController`, `SmsWebhookController` | Outside the web group (no session, no CSRF), signature-checked, re-verified with the provider, deduplicated by unique key, rate limited |
| Payments | `PaymentVerificationService`, `FeeCheckoutService`, `RefundService` | Amount, currency and reference matched against the provider's own record; browser return never trusted |
| Files | `SchoolStorageUsage`, `SchoolDocumentService`, `FinanceAttachmentService`, `ProfilePhotoService` | Private disk, ULID file names, content-based type check, downloads authorized and sent as attachments. **The private disk is also served at `/storage/{path}` (GET and PUT) for signed URLs that the application never issues.** |
| Raw SQL | Reports and analytics | All interpolated fragments are constants or validated choices; values are bound |
| Mass assignment | Models | No model has `$guarded = []`; services set attributes explicitly |
| Output | React pages | No `dangerouslySetInnerHTML`; React escapes all text |
| Redirects | Controllers | Only fixed paths or the server-stored intended URL |
| Logging | `Log::` calls | No request bodies, passwords, tokens or secrets |
| Cache | Whole application | No tenant data is cached (only global command locks and Spatie's permission catalogue), so the cache cannot leak between schools |
| Queued jobs | `TenantAware`, `RestoreSchoolContext`, `RestoreNotificationSchoolContext` | All four school jobs and the school email notification restore their school |
| Headers and cookies | `bootstrap/app.php`, `config/session.php` | **No security headers.** **The session cookie is not marked secure unless `SESSION_SECURE_COOKIE` is set.** Trusted hosts and proxies are configured. |
| Dependencies | `composer audit`, `npm audit` | **`nesbot/carbon` 3.16.1 (two advisories, fixed in 3.17.0); `spomky-labs/pki-framework` 1.6.4 (one advisory, fixed in 1.6.5; only used by Fortify's passkey support, which is off).** npm production dependencies: none; development tooling only: 5 |

## 4. Known limitations from earlier phases

- No payment provider sandbox or live transaction; no real webhook received (Phases 7, 11).
- No SMS provider exists; only the fake driver (Phase 13).
- No mail transport tested beyond the log mailer (Phases 8, 12).
- No browser verification in any phase.
- Prices are unset by design; storage and SMS quantities are those the platform operator entered.
- Fee collection by category is exact only for fully paid or unpaid invoices (Phase 14.1).
- Sign-ins are in the school log only from Phase 14 on.
- The 13.1 full suite was 805/806 (one random fixture, fixed since); Phases 14 and 14.1 had focused runs only.

## 5. Potential regressions to watch

- Spatie team context on reused `User` objects (Phase 9.2 fix), especially across nested `SchoolContext::runAs` calls.
- Shared services changed in later phases: `EntitlementService` (Phase 14 refactor), `SimplePdf` and `SpreadsheetReader`
  (Phases 14 and 14.1), audit models (append-only builder, Phase 14.1).
- Phase 10.1 teaching-role assignment policy and the School Administrator's restrictions.

## 6. Areas that need manual verification

- Every page in a real browser, on desktop and phone (no browser tooling is available to this work).
- Payment providers in sandbox mode, including real webhook delivery to a public URL.
- Real e-mail delivery and an SMS provider, once chosen.
- Production configuration: HTTPS, secure cookies, `APP_DEBUG=false`, queue workers and the scheduler, backups.

## 7. Issues to correct before deployment

See the [issue register](issue-register.md).
