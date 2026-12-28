# Testing and security (Phase 15)

Phase 15 validated Phases 1–14.1 for quality, reliability and security, and corrected what it found. It added no
features and redesigned no module.

| Document | Contents |
|---|---|
| [inventory.md](inventory.md) | Stage A: existing tests, untested critical paths, security-sensitive paths, known limitations, regressions to watch, manual checks |
| [issue-register.md](issue-register.md) | Every issue found, by severity, with its status and evidence; production settings; production blockers |
| [concurrency.md](concurrency.md) | Independent-process race checks: how they run, and their results before and after the fixes |
| [performance.md](performance.md) | Page performance measurement on the development machine, under load and quiet; nothing changed because of it |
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

No migration was added and no existing test was weakened (`tests/Pest.php` only gained the new `Feature/Security`
folder). One existing assertion was corrected after the full suite: `SubscriptionPagesTest` still expected the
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
