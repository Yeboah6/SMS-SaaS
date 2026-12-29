# Issue register (Phase 15)

Every issue found while testing and hardening Phases 1–14.1. Severity is the impact if the issue were exploited or
reached production unchanged:

- **Critical**: cross-school data exposure, payment or credit fraud, or account takeover without user interaction.
- **High**: one of those that needs an unusual precondition, or a serious integrity failure.
- **Medium**: an information leak, missing defence in depth that a common attack relies on, or a known vulnerable
  dependency.
- **Low**: a weakness with a narrow or unlikely route to harm.
- **Informational**: no defect; a decision or configuration to keep in mind.

Status is one of: **Fixed** (changed and verified by a test), **Deferred** (left as it is, with the reason),
**Deployment** (a production setting, nothing to change in code) or **Open**.

No Critical or High issue was found. A Medium integrity defect in approvals (P15-07, in two places) and a Low one (P15-08) were
found only by the independent-process races; the existing sequential tests could not show them.

## Application issues

| ID | Severity | Issue | Where | Status | Evidence |
|---|---|---|---|---|---|
| P15-01 | Medium | Password reset said whether an address has an account ("We can't find a user with that email address"). Anyone could test which e-mail addresses are registered. | Fortify's password-reset-link responses | **Fixed**: `App\Http\Responses\PasswordResetLinkResponse` answers every request with the same message (and the same JSON for API clients); a link is still only sent to a real account. | `AuthAndHttpHardeningTest`: known, unknown and repeated addresses receive the identical message; one notification only |
| P15-02 | Medium | The forgot-password and reset-password forms had no rate limit, so they could be used to flood an address with e-mails or to guess reset tokens at speed. | `password.email`, `password.update` routes | **Fixed**: `throttle:password-reset`, 5 per minute and 30 per hour per IP address. | `AuthAndHttpHardeningTest`: the 6th request in a minute is refused with 429; `RouteAuthorizationInventoryTest` checks the middleware |
| P15-03 | Medium | No security headers: pages could be framed by another site (clickjacking) and browsers could sniff file types. | Web middleware group | **Fixed**: `App\Http\Middleware\SecurityHeaders` sets `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` (camera, microphone, location off) and a `Content-Security-Policy` of `frame-ancestors 'self'; base-uri 'self'; object-src 'none'`; `Strict-Transport-Security` on HTTPS requests only. A header a response already has is never replaced. | `AuthAndHttpHardeningTest`: on the sign-in page, a school page, a refused page and a file download; HSTS only over HTTPS |
| P15-04 | Medium | Known vulnerable dependencies: `nesbot/carbon` 3.16.1 (two published advisories, fixed in 3.17.0) and `spomky-labs/pki-framework` 1.6.4 (one advisory; only used by passkey support, which is off). | `composer.lock` | **Fixed**: `composer update nesbot/carbon spomky-labs/pki-framework` (3.17.0 and 1.7.0, no other package changed). `composer audit`: no advisories. | `composer audit` output |
| P15-05 | Low | The session cookie was only marked `Secure` when `SESSION_SECURE_COOKIE` was set, and `.env.example` set it to `false`, so a production copy of the example would send the session cookie over plain HTTP. | `config/session.php`, `.env.example` | **Fixed**: unset means secure in production and plain in local development; `.env.example` no longer sets it. | Configuration read back in `AuthAndHttpHardeningTest` (HttpOnly, SameSite=Lax, host-only) |
| P15-06 | Low | The private `local` disk was served at `/storage/{path}` (GET and PUT) for temporary signed URLs. The application never issues such URLs, so the routes were unused attack surface over private school files. | `config/filesystems.php` | **Fixed**: `serve => false`; private files are only sent by controllers after authorization. 546 routes became 544. | `RouteAuthorizationInventoryTest`: the routes are gone and the URL answers 404 |
| P15-07 | Medium | An edit to a pending expense or discount checked "still pending" on the copy its request had loaded and then saved without the row lock that approval takes. An edit arriving while the approval was being saved went through afterwards: the expense or discount stayed approved with an amount or value its approver never saw. Whoever recorded the request could defeat independent approval (Phase 11.1) by repeating the edit around the moment of approval. | `ExpenseService::update`, `ReductionService::updateDiscount` | **Fixed**: the status check and the change happen inside a transaction on the row locked with `lockForUpdate`, as decisions do; an edit after a decision is refused. | Independent-process races `expense-edit` and `discount-edit` (approve × 4 and edit × 4 at once). Before: in 3 of 3 runs each, the expense approved at 420.00 ended at 999.00 and the 10% discount at 50%, with 4 edits recorded after the approval. After: 2 of 2 runs each, every edit refused, amount and value as approved. `ApprovalRaceGuardsTest` (copies loaded before the decision) |
| P15-08 | Low | Revoking an approved discount or scholarship award, and voiding an approved expense, checked the status on the request's copy without a row lock. Two at the same moment (or a double submit) both succeeded and were both audited. | `ReductionService::revoke`, `ExpenseService::void` | **Fixed**: same row-lock pattern. | Race `revoke`: before, 8 of 8 revocations succeeded with 8 audit entries; after, 1 succeeded, 7 refused, 1 audit entry. `ApprovalRaceGuardsTest` |
| P15-09 | Low | `npm audit` reports 5 vulnerabilities (1 moderate, 2 high, 2 critical) in development tooling only (the Vitest dependency chain). None is in the production bundle (`npm audit --omit=dev`: 0). | `package-lock.json` | **Deferred**: fixing needs a major Vitest upgrade, outside the scope of a hardening phase; nothing of it ships. | `npm audit`, `npm audit --omit=dev` |
| P15-10 | Informational | Under extreme database load, a sale waiting for another sale's stock lock can exceed MySQL's lock wait timeout (50 s) and fail with a server error instead of the "only N in stock" message. Nothing is recorded for the failed sale (its transaction rolls back), so stock stays exact. Seen once, while migrations ran on the same server: each sale took 36–98 s. | `SaleService::sell` (any locked operation) | No change: integrity holds; the cure is a database that is not overloaded. Under normal load the same race gave the friendly message to every refused worker. | Races `stock` (recorded run and quiet rerun) |
| P15-11 | Informational | Processing a stored payment webhook does not lock the event row. Duplicates are already stopped when they arrive (unique key) and the payment itself is locked while it is verified. | `WebhookProcessingService::process` | No change | Race `webhook`: four deliveries of one event and four return-page checks gave one payment, one receipt, one period |
| P15-12 | Informational | There is no "verify your e-mail address" feature. Ownership of an address is proved by the registration-confirmation link and by invitation tokens, which are the only ways to obtain an account. | Fortify features | No change (design) | Earlier phases' registration and invitation tests |
| P15-13 | Informational | No static analysis tool (PHPStan/Larastan) is installed. | `composer.json` | Not installed (no unnecessary dependencies); Pint and ESLint ran | — |
| P15-14 | Low (test defect) | A Phase 6 test still expected the platform dashboard's `pending.revenue` placeholder, which Phase 14 replaced on purpose with real recurring revenue (`revenue`). The product, its page and the Phase 14 tests agree on the new shape; only this assertion was stale (Phase 14 ran focused tests only, which did not include this file). | `tests/Feature/Subscriptions/SubscriptionPagesTest.php` | Fixed: the assertion now checks the Phase 14 contract exactly (no `pending`; with only a trial running, `revenue` counts nothing), the same form as `SchoolManagementTest`. Stricter than before, not weaker. | Full suite: the only failure; focused rerun in report section 16 |
| P15-15 | Medium | Adding or editing a teacher or staff member from the form failed with "Add fillable property [staff_number]" outside production. The form always sends `staff_number` (empty when blank), and `StaffService` passed it to `fill()`, where strict mode refuses a field that is not fillable. In production the field would have been dropped silently, so the form worked there. Tests called the service without the field. Reported by the owner on 2026-12-28 (two failed attempts in school 5, nothing saved). | `StaffService::create`, `StaffService::update` | Fixed: `staff_number` is removed before filling, as `StudentService` already does for the admission number; it is still only set through the numbering check (format, unique in the school) or generated. **Not** added to `$fillable`: on update that would set the number before the check and skip it. | New test in `StaffAndIdentityTest` (form-shaped requests: blank, typed, bad, duplicate, edited): failed before the fix, passes after; People tests 51 + 7 |

## Production configuration (Deployment)

Nothing to change in code; each must be set on the production server and checked in Phase 16.

| ID | Setting | Required in production |
|---|---|---|
| P15-D1 | `APP_ENV`, `APP_DEBUG`, `LOG_LEVEL` | `production`, `false`, `warning` or `error` (`.env.example` has development values) |
| P15-D2 | HTTPS | The site and every school sub-domain on HTTPS; `TRUSTED_PROXIES` set if a load balancer terminates TLS, so `Secure` cookies and HSTS apply |
| P15-D3 | `INERTIA_DEVTOOLS_ENABLED` | Unset (devtools only work locally) |
| P15-D4 | `SESSION_SECURE_COOKIE` | Unset or `true` |
| P15-D5 | `SESSION_ENCRYPT` | `false` is acceptable (database sessions hold only ids and flash messages); `true` if the database is shared |
| P15-D6 | HSTS `includeSubDomains`/`preload`, a script `Content-Security-Policy` | Decide at deployment: both depend on the final domains and on how assets are served |
| P15-D7 | Queue worker and scheduler | Running (webhook processing, SMS, notifications, subscription lifecycle and reconciliation depend on them) |
| P15-D8 | Backups | Database and the private disk |

## Production blockers (not verifiable in this environment)

These are not defects found; they are checks that could not be made here and must be made before real use.

| Area | What is missing |
|---|---|
| Payments | No sandbox transaction with Paystack or Flutterwave; no real webhook delivered to a public URL. All payment tests use controlled fakes. |
| SMS | No SMS provider has been chosen; only the fake driver was used. No real SMS sent. |
| E-mail | No mail transport tested beyond the log and array mailers. |
| Browser | No page was verified in a real browser (no browser tooling is available to this work). |
| Prices | Plan prices, SMS bundle prices and storage are unset until the platform operator enters them (by design). |
