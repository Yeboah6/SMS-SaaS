# Phase 15 report: testing and security hardening

Phase 15 validated Phases 1–14.1 (including 13.1 and 14.1) and corrected what it found. It followed the stages of the
specification: assessment (A), focused tests (B), corrections (C), regression (D), code quality (E), one full suite
at the end (F). Nothing here claims a check that was not made; section 20 lists what was not tested.

A passing suite is not taken as proof that there are no vulnerabilities: the security-sensitive code was also read
directly (see [inventory.md](inventory.md), section 3).

## 1. Scope

Quality, reliability and security of the existing modules. No module was rebuilt or redesigned, no feature was added,
no migration was added, nothing was deployed, no live credential was configured, no real SMS or payment was made, and
nothing was committed. One existing test assertion was corrected (P15-14); no test was weakened.

## 2. Assessment (Stage A)

[inventory.md](inventory.md): existing tests by area, untested critical functionality, security-sensitive paths,
known limitations, potential regressions, manual verification areas, issues to correct.

## 3. Authentication and account security

| Check | How | Result |
|---|---|---|
| Sign-in, suspension, sign-out of suspended users, invitations (hash only, expiry, reuse, tampering, cross-school), platform access | Existing Access tests (10 files) | Pass in the Stage D regression |
| Session fixation: a new session id on sign-in; sign-out invalidates the session and the CSRF token | New `AuthAndHttpHardeningTest` | Pass |
| Account enumeration through password reset | Read, then tested | **Found (P15-01), fixed**: one message for every address |
| Rate limits on sign-in, password reset, registration, invitation acceptance, password confirmation | New `RouteAuthorizationInventoryTest`, `AuthAndHttpHardeningTest` | **Password-reset forms had none (P15-02), fixed**; the others were in place |
| Password rules | Read (`Password::defaults`) | Production: at least 12 characters, mixed case, numbers, checked against known breaches |
| Session cookie | Configuration test | HttpOnly, SameSite=Lax, host-only; **Secure was off unless set (P15-05), fixed** |
| CSRF | Tested with the check switched on (Laravel skips it in tests) | Missing, forged and cross-site (`Sec-Fetch-Site: same-site`) requests refused; the web group carries the middleware; webhooks are outside it |

## 4. Multi-tenancy and data isolation

| Check | How | Result |
|---|---|---|
| Every table with `school_id` has a model under the fail-closed school scope (or is listed with its reason) | New `TenantIsolationInventoryTest` (structural, from the database schema and the model classes) | Pass: 93 scoped, 10 listed (platform tables, Spatie's team tables, a pivot, notifications) |
| Every scoped model refuses to query without a school, filters by the current school, refuses cross-school writes | Same test, for every scoped model | Pass |
| Route-bound models in school and portal routes are scoped | Same test | Pass |
| Queued jobs and the school e-mail notification restore their school | Same test plus existing `StorageAndJobsTest` | Pass |
| No tenant data in the cache | Same test (source scan) | Pass |
| Spatie team context on reused `User` objects, nested context switching, queue context restoration (Phase 9.2 fixes) | Existing `TenantRoleIsolationTest`, `ContextIsolationTest`, `SchoolContextTest`, `StorageAndJobsTest` | Pass in the Stage D regression; the fixes are unchanged |
| Isolation with independent processes | Every race ran in separate processes with their own connections; each worker set its own school context | Pass (no cross-school effect seen; the races use one school each, so this is not a dedicated cross-school process test) |

## 5. Authorization

| Check | How | Result |
|---|---|---|
| Every school, platform and portal route carries `can:` or is on a reviewed list of 24 that authorize in their controllers | New `RouteAuthorizationInventoryTest` | Pass: 517 routes; a new route without a check fails the test |
| Exact list of public routes | Same test | Pass |
| Phase 10.1 role-assignment policy, School Administrator restrictions, report permission matrix (14.1) | Existing tests | Pass (Stage D and earlier 14.1 runs) |

No permission was granted to make a test pass.

## 6. Subscriptions and entitlements

Existing Subscriptions tests (lifecycle, capacity and add-ons, SMS allowance) ran in the Stage D regression after the
Carbon update: pass. Capacity under real concurrency: race `capacity`, pass. In the full suite every Subscriptions
test passed except one stale assertion in `SubscriptionPagesTest` (P15-14: it expected the dashboard's revenue
placeholder that Phase 14 replaced); corrected, and the file passed in a focused run.

## 7. Payments and financial security

| Check | How | Result |
|---|---|---|
| Webhook signatures, duplicates, forged bodies, out-of-order events, re-verification with the provider | Existing Payments tests | Pass (Stage D) |
| Duplicate webhook against return-page verification, at the same moment | Race `webhook` (fake Paystack API) | Pass: one payment, one receipt, one period |
| An unverified payment never activates a subscription, adds credits or completes a school payment | Existing tests (Phases 7, 11, 13) | Pass |
| Refunds | Existing `ProviderRefundTest`, `FeePaymentsTest`; race `refund` | Pass: one refund out of eight |

All provider calls were controlled fakes. No sandbox or live transaction was made (production blocker, section 20).

## 8. Academic integrity

No Phase 15 change touches academic code. The existing Academics tests (attendance, examinations and results,
promotion, timetable and calendar, HTTP access) passed in the full suite (section 16).

## 9. Finance and inventory integrity

| Check | How | Result |
|---|---|---|
| Fee payments, allocation, reductions, expenses, reports, inventory | Existing tests | Pass (focused and Stage D) |
| Payment allocation and duplicate transaction references at the same moment | Race `allocation` | Pass |
| Stock deductions at the same moment | Race `stock` | Pass |
| Approval decisions at the same moment | Race `approval` | Pass |
| Edits against approvals | Races `expense-edit`, `discount-edit` | **Failed: an approved expense or discount could be changed afterwards (P15-07, Medium), fixed** |
| Revocations and voids | Race `revoke` | **Failed: repeated (P15-08, Low), fixed** |

## 10. Portals and communication

Portal security (existing `PortalSecurityTest`) passed in Stage D. The other portal and communication tests passed in
the full suite. Real e-mail delivery was not tested (no mail transport); SMS used the fake driver only.

## 11. Storage, files and exports

| Check | How | Result |
|---|---|---|
| Quota under concurrent uploads | Race `storage` | Pass |
| Private disk exposure | Read; `RouteAuthorizationInventoryTest` | **`/storage/{path}` served the private disk for signed URLs (P15-06), fixed** |
| Downloads authorized and sent as attachments, with security headers | Existing tests; `AuthAndHttpHardeningTest` (CSV export) | Pass |
| Export integrity (14.1) | `ExportIntegrityTest` | Pass (Stage D) |

## 12. Reports and audit

The 14.1 fixes were preserved: `ExportIntegrityTest` passed in Stage D; `AuditProtectionTest`, `ReportPermissionsTest`
and `ReportCalculationsTest` passed in the full suite. Audit entries for the approval paths were counted in the races
(one per decision after the fixes).

## 13. Concurrency and performance

- Concurrency: 11 scenarios with up to 12 independent PHP processes each: [concurrency.md](concurrency.md). Three
  scenarios failed before the fixes and pass after them; the other eight passed.
- Performance: lazy loading throws outside production (`Model::shouldBeStrict`), so every page test also catches lazy
  N+1 queries. New `QueryScalingTest`: students, fee invoices, fee payments, inventory items and the audit log make the
  same number of queries with 3 rows as with 12 (pass). Load and throughput were not measured.
- Page timings, measured after the full suite at the owner's request: [performance.md](performance.md). On a quiet
  machine, 77 of 90 school pages and 30 of 31 platform pages take under 100 ms on the server. The slowness felt on the
  development machine comes mainly from its environment (test suites sharing MySQL, a hard disk, minimal MySQL
  settings, a one-request-at-a-time server). No change was made because of it.

## 14. Application and infrastructure security

| Check | Result |
|---|---|
| Security headers | **Missing (P15-03), fixed** |
| Secrets: `.env` never committed; `.env.example` holds placeholders only; no secret logged or sent to the frontend (Phases 7, 13 tests) | Pass |
| Raw SQL, mass assignment, output escaping, redirects | Read: no defect (inventory section 3) |
| `composer audit` | **Two packages with advisories (P15-04), updated**; now no advisories |
| `npm audit` | Production dependencies: 0. Development tooling: 5 (P15-09, deferred) |
| Static analysis | Not available (no PHPStan/Larastan; not installed) |

Production settings to make at deployment: issue register, "Production configuration".

## 15. Browser verification

**Not performed.** No browser tooling is available to this work, so no page was verified in a browser. All page
checks are server-side (Inertia responses, HTTP status, headers).

## 16. Execution and results

| Stage | What ran | Result |
|---|---|---|
| B: new security tests, first run | 3 files, 17 tests | 14 passed, 2 failed, 1 error (test mistakes: an empty-string session domain, a Pest `toContain` misuse, the web group read from the router instead of the HTTP kernel); fixed |
| B: new security tests, rerun | 3 files, 17 tests | **17/17 passed** (1,091 assertions) |
| B: `QueryScalingTest`, first run | 1 test | 1 error (fixture: Basic 1 has streams, so new pupils need one); fixed |
| B/C: races | 11 scenarios | See section 13 |
| C/D: focused run after the fixes | 7 files: `ApprovalRaceGuardsTest`, `QueryScalingTest`, independent approval, reductions, expenses and reports, finance authorization, inventory | **45/45 passed** (1,031 assertions) |
| D: regression | 34 files: Access (10), Auth, Tenancy (5), Security (3), fee payments, fee set-up and invoicing, online fee payments, provider refunds, Payments (4), storage, subscription lifecycle, capacity and add-ons, SMS allowance, portal security, platform users, export integrity | **343/343 passed** (3,715 assertions) |
| E: Pint | All changed and new PHP files | Pass |
| E: ESLint | `npm run lint` | 0 errors, 3 warnings (unchanged, earlier phases) |
| E: Prettier | `resources/js`, `tests/js` | Pass |
| E: Vitest | 3 files | 17/17 passed |
| E: build | `npm run build` | Pass |
| F: full suite (once) | `php artisan test --parallel --processes=4`, 2026-12-27 21:35 to 2026-12-28 06:32 (8 h 57 min) | **883 tests: 882 passed, 1 failed** (11,223 assertions). The failure was a stale Phase 6 assertion on the dashboard placeholder that Phase 14 replaced (P15-14, test defect, not product) |
| F: after the P15-14 correction | Focused: `SubscriptionPagesTest`, plus the two dashboard test files `SchoolManagementTest` and `PlatformAnalyticsTest` | **45/45 passed** (644 assertions) |

No focused run above is a full-suite result. The full suite was not run again after the one-assertion test correction
(the specification: no automatic rerun of the 8–9-hour suite for an isolated test correction), so the last full-suite
result is 882 of 883, and the corrected test has passed only in the focused run.

## 17. Database and migration integrity

- Rollback and re-migration on `sms_saas_p12c_testing`: migrated 37 → 40, rolled back all 40 (only the `migrations`
  table left), migrated again: 40 migrations, 124 tables.
- Schema compared (columns with types, nullability and defaults; indexes; foreign keys with their rules) between that
  fresh database, the two incrementally migrated test databases and the development database (read only): identical,
  2,935 entries each (1,707 columns, 825 indexes, 403 foreign keys).
- Foreign keys: 283 RESTRICT, 109 SET NULL, 11 CASCADE. Every CASCADE is on a dependent detail row (announcement
  recipients and targets, Spatie pivots, notification preferences, school domains, profiles and settings); none on
  student, staff, enrolment, academic or financial history.
- Development database: no command was run against it except read-only queries. Before the full suite, row counts of
  all 124 tables and the SaaS and finance checksums were identical to the end of Phase 14.1. After it, the SaaS and
  finance checksums were still identical; five counts had grown from the owner's own use of the site overnight (two
  sign-ins, one supplier in school 5 at 01:00, their audit entries, sessions and a cache row), none from this work.
- Test databases only: the races used `sms_saas_p12b_testing`, the regression `sms_saas_p12a_testing`, focused runs
  `sms_saas_testing`.

## 18. Documentation

This folder: [README.md](README.md), [inventory.md](inventory.md), [issue-register.md](issue-register.md),
[concurrency.md](concurrency.md), [performance.md](performance.md) and this report. `docs/08-testing/testing.md` has a Phase 15 section.

## 19. Scope compliance

No Phase 16 work, no deployment, no live payment credentials, no real SMS, no live financial transaction, no commit.

## 20. Summary of status

| Status | Items |
|---|---|
| Tested and passed | Sections 3–12 as listed; 8 race scenarios; route, tenancy and header inventories; query scaling; schema and migration integrity; code quality; full suite 882 of 883 |
| Tested and failed, then fixed | P15-01 password-reset enumeration; P15-02 password-reset throttling; P15-03 security headers; P15-04 vulnerable dependencies; P15-05 secure cookie; P15-06 private disk served; P15-07 edits after approval; P15-08 repeated revocation and void; P15-14 stale test assertion (fix verified in a focused run, not a second full suite) |
| Deferred | P15-09 npm development-tool advisories |
| Not tested | Browser rendering; payment provider sandbox and real webhooks; real SMS; real e-mail delivery; load and throughput; production HTTPS and server configuration |
| Production blockers | The "not tested" items above for payments, SMS, e-mail and browser; the production settings in the issue register; prices to be entered by the platform operator |
