# Testing and security (Phase 15)

Phase 15 validated Phases 1–14.1 for quality, reliability and security, and corrected what it found. It added no
features and redesigned no module.

| Document | Contents |
|---|---|
| [inventory.md](inventory.md) | Stage A: existing tests, untested critical paths, security-sensitive paths, known limitations, regressions to watch, manual checks |
| [issue-register.md](issue-register.md) | Every issue found, by severity, with its status and evidence; production settings; production blockers |
| [concurrency.md](concurrency.md) | Independent-process race checks: how they run, and their results before and after the fixes |
| [performance.md](performance.md) | Page performance measurement on the development machine, under load and quiet; what was applied afterwards at the user's request (pages that show first and load their slower parts afterwards, early loading of pages) |
| [report.md](report.md) | The Phase 15 report: what was tested and how, results, fixes, what was not tested |

## Changes made in Phase 15

| Change | Files |
|---|---|
| One answer for every password-reset request, whether or not the address has an account | `app/Http/Responses/PasswordResetLinkResponse.php`, `app/Providers/FortifyServiceProvider.php` |
| Rate limit on the forgot-password and reset-password forms (5 a minute, 30 an hour per IP) | `app/Providers/FortifyServiceProvider.php` |
| Security headers on every web response; HSTS over HTTPS | `app/Http/Middleware/SecurityHeaders.php`, `bootstrap/app.php` |
| Secure session cookie by default in production | `config/session.php`, `.env.example` |
| Private disk no longer served at `/storage/{path}` | `config/filesystems.php` |
| Carbon 3.17.0 and pki-framework 1.7.0 (security advisories) | `composer.lock` |
| Edits, voids and revocations of approval records checked and written under the row lock | `app/Services/Finance/ExpenseService.php`, `app/Services/Finance/ReductionService.php` |
| Staff form no longer fails on the staff number (P15-15, reported after the Phase 15 report) | `app/Services/People/StaffService.php`, `tests/Feature/People/StaffAndIdentityTest.php` |

## Changes after Phase 15, at the user's request

| Change | Files |
|---|---|
| The school dashboard, finance dashboard and subscription page show first and load their slower parts in a second request (Inertia deferred props), with placeholders | `app/Http/Controllers/School/DashboardController.php`, `app/Http/Controllers/School/Finance/FinanceDashboardController.php`, `app/Http/Controllers/School/SubscriptionController.php`, `app/Services/Subscriptions/SubscriptionPresenter.php`, the three pages, `resources/js/components/shared/loading-skeleton.jsx` |
| Menu pages' JavaScript loaded while the browser is idle and when a link is pointed at or pressed | `resources/js/utils/pages.js`, `resources/js/app.jsx`, `resources/js/components/navigation/sidebar-nav.jsx`, `resources/js/constants/navigation.js` |
| Menu links prefetch a page's data when pressed (a few main links on hover), with cache rules | `resources/js/utils/prefetch-guards.js`, `resources/js/components/navigation/sidebar-nav.jsx` |
| GET routes that record something when opened refuse prefetches (14 routes) | `app/Http/Middleware/RefusePrefetch.php`, `bootstrap/app.php`, `routes/school.php`, `routes/portals.php`, `routes/platform.php` |
| Out-of-date page texts corrected (2026-12-28): the platform school page's Usage tab now shows student capacity and the active student count to users with `platform.subscriptions.view`; "Not available yet / Arrives" panels that were really permission notices now say "No access"; the SMS, attendance-alert and finance settings texts, the staff Classes tab, the welcome page and the disabled header search no longer promise later phases | `app/Http/Controllers/Platform/SchoolController.php`, `resources/js/components/shared/no-access-panel.jsx` (replaces `pending-panel.jsx`), `resources/js/pages/platform/schools/show.jsx`, `resources/js/pages/platform/dashboard.jsx`, `resources/js/components/communication/account.jsx`, `resources/js/components/school-settings/preferences-form.jsx`, `resources/js/pages/school/settings/preferences.jsx`, `resources/js/pages/school/staff/show.jsx`, `resources/js/pages/welcome.jsx`, `resources/js/components/navigation/app-shell.jsx`, `tests/Feature/People/CapacityIntegrationTest.php` |
| Validation messages name the field in words (2026-12-29): "The class field is required." rather than "The school class id field is required.", "The term 2 name field is required." rather than "The terms.1.name field is required." Names come from `lang/en/validation.php`, or are made from the field key; messages written for a field are unchanged | `lang/en/validation.php`, `app/Support/FieldNames.php`, `app/Providers/AppServiceProvider.php`, `tests/Feature/Validation/FieldNamesTest.php`, `tests/Pest.php` |
| Field errors shown in one format (2026-12-29): red outline and a warning sign in the field, the message under it naming the field. The browser's own checks (an empty required field, an email address without "@", a number out of range) no longer show the browser's pop-up bubble but a message under the field in the server's wording | `resources/js/utils/form-validity.js`, `resources/js/app.jsx`, `resources/js/components/shared/input-error.jsx`, `resources/css/app.css`, `tests/js/form-validity.test.js` |
| Tests: `tests/Feature/Security/EarlyLoadingTest.php`, `tests/js/preloading.test.js`, one new layout test; the dashboard and finance dashboard assertions in `AcademicHttpTest`, `PortalSecurityTest` and `ExpensesAndReportsTest` now load the deferred data, checking the same values | |

See [performance.md](performance.md) for the details and the query counts.

No migration was added and no existing test was weakened (`tests/Pest.php` only gained the new `Feature/Security`
and `Feature/Validation` folders). One existing assertion was corrected after the full suite: `SubscriptionPagesTest` still expected the
dashboard placeholder that Phase 14 replaced with real revenue; it now checks the Phase 14 contract exactly (P15-14).

## Tests added in Phase 15

| File | Tests | Subject |
|---|---|---|
| `tests/Feature/Security/RouteAuthorizationInventoryTest.php` | 5 | Every route's middleware: authorization, CSRF group, public routes, throttles, no file serving |
| `tests/Feature/Security/TenantIsolationInventoryTest.php` | 6 | Every `school_id` table, foreign keys, fail-closed scoping of every scoped model, route-bound models, queued jobs, no cached tenant data |
| `tests/Feature/Security/AuthAndHttpHardeningTest.php` | 6 | Session fixation, password-reset enumeration and throttling, CSRF (with the check switched on), cookies, security headers |
| `tests/Feature/Security/QueryScalingTest.php` | 1 | List pages run the same number of queries for 3 rows or 12 |
| `tests/Feature/Finance/ApprovalRaceGuardsTest.php` | 7 | Edits, voids and revocations after a decision are refused |
| `tests/Concurrency/race.php`, `run.sh` | 11 scenarios | Independent-process races (not part of the Pest suite; see [concurrency.md](concurrency.md)) |

Run the races against a migrated `*_testing` database only:

```
DB_DATABASE=sms_saas_p12b_testing bash tests/Concurrency/run.sh <scenario> [workers]
```
