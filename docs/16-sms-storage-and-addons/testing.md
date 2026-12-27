# Testing (Phase 13)

## Mocked versus real

| Area | How it was tested | Real-world verification |
|---|---|---|
| SMS sending, charging, retries | `fake` adapter (`FakeSmsOutbox`): accepts, refuses or times out as each test says | **None.** No provider was selected; no SMS was sent |
| Delivery reports | Signed requests in the fake adapter's format to the real webhook route | **None.** No real provider webhook was received |
| Top-ups and add-on payments | Phase 7 flow with the provider API faked (`Http::fake`) or the test outcome receiver | **None.** No sandbox or live payment |
| Refund of an add-on payment | Phase 7 refund flow with the Paystack refund API faked | **None** |
| Concurrency | Row locks; the locked re-check exercised one call after another in one process | Not run with parallel processes |
| Pages | Inertia responses (component and props) in feature tests; ESLint, Prettier, Vitest, production build | **Not clicked through in a browser** |

Test credentials are obviously fake constants (`test-sms-api-key-not-real-0001`, …) in `tests/Helpers/Sms.php`.

## Test files

Helpers in `tests/Helpers/Sms.php`: `smsProvider()` (the fake provider, complete, active, default, created through
`SmsProviderService`), `smsCredits()`, `smsIncluded()`, `smsWallet()`, `smsPolicy()`, `schoolSmsOn()`, `queueSms()`,
`smsReport()` / `smsSignature()` / `postSmsReport()`, `rejectNext()`, `unreachable()`, `bulkInput()`.

| File | Tests | Covers |
|---|---|---|
| `Sms/SmsProvidersTest` | 5 | Credentials and webhook secret encrypted at rest, masked, absent from pages and audits, kept when left blank; config not serialisable; platform-only (school hosts 404, school users 403, billing admins read-only); activation needs credentials; one default; unavailable without a provider; fake driver refused in production; adapter contract and normalisation |
| `Sms/SegmentationTest` | 4 | GSM-7, extension characters, UCS-2, multipart limits, shortening, credits per segment, phone normalisation |
| `Sms/SendingAndChargingTest` | 9 | Charged once on acceptance ("submitted", not delivered); segments and included-first; refusal and unreachable provider refunded once after the attempts; not enough credits skipped; competing sends for the last credit; duplicate prevention; unusable numbers and suspended subscriptions; tenant context restored on the worker |
| `Sms/DeliveryReportsTest` | 6 | Signed report applied once (duplicate webhook); unsigned, wrongly signed, altered, switched-off, unknown provider and unreadable reports refused and recorded; reports matched only to the reporting provider's messages; undelivered kept charged or returned once by policy; final statuses never overwritten; `sms:process` re-queues, closes interrupted sends with refunds, polls and closes reports |
| `Sms/BulkSmsTest` | 9 | Server-side preview with masked numbers, de-duplication and opt-outs, nothing written; confirm queues, charges, completes and audits; changed recipients, text or forged token refused; browser recipient lists, costs and school ids ignored; credits, the school's SMS switch, foreign classes and streams; class and stream targeting; one send at a time; `sms.send` required; texts hidden from `sms.view`-only roles; cross-school batches 404; prefill from a published announcement and no SMS on publishing |
| `Sms/WalletAndAllowanceTest` | 8 | Term-end expiry as the default (13.1): on closing the term, once, never purchased credits; after the end date without closing, from the daily job, school by school, no allowance for an ended term; carry-over as a chosen policy (monthly renewals: `Subscriptions/SmsAllowanceTest`, under the default); trial policy; platform adjustments (reason, idempotent key, no overdraft, audit, read-only billing admin); no school route or service path to change a wallet or allowance; top-up only after verified payment, not on redirect or failure, once; ledger consistency, CHECK constraint, `inconsistent()` and the reconciliation page |
| `Sms/SmsSecurityTest` | 4 | School notifications by SMS through the wallet, once, "sent" = accepted; `sms_unavailable` without a provider; no credentials, secrets or ciphertext on any school or platform page; platform pages by permission, dashboard and school page figures; an account in two schools kept apart (wallets, logs, batches, tokens) |
| `Sms/ListQueriesTest` | 1 | Ten school and platform list pages run the same number of queries with 2 and with 8 rows (no N+1) |
| `Storage/StorageQuotaTest` | 7 | Upload recorded once with category, size and uploader; pages without paths or names; private download unchanged; soft-deleted documents keep usage; replaced photo and removed logo free storage; quota refusal removes the written file; storage add-on counts only once paid; suspended subscription falls back to plan storage and keeps files; files still download while an upload is refused (13.1); storage not configured refuses every kind of upload with the explanation, keeps existing files and their usage, does not become a quota through a paid add-on, offers and sells no storage add-ons, shows as not configured to the school and the platform, and cannot be removed again from a plan in use (13.1); no subscription refuses uploads, a trial uses its plan's storage (13.1); `storage:scan` once without moving files; cross-school isolation, `storage.view`, platform page without paths |
| `Subscriptions/AddonRequestsTest` | 6 | One open request per add-on; per-request maximum; withdrawal with invoice cancellation and audit, refused when paid, while a checkout is in progress, for another school or without `subscription.manage`; school id in the request ignored; suspended subscription refused; capacity in blocks of 50 and storage only after payment; a (mocked) refund keeps the add-on; school and platform add-on pages with payment and fulfilment state |

Vitest: `tests/js/sms.test.js` (4) checks the browser segment counter against the same cases as the PHP segmenter.

## Earlier tests changed

- `tests/Feature/Schema/MigrationsTest.php`: expects the five Phase 13 tables, checks them in the rollback test, and
  moves `sms_messages` from the "competing names" list to the implemented list (Phase 13 created it); new competing
  names (`sms_logs`, `sms_credits`, `storage_usages`, `uploads`, `addon_purchases`, …) are refused.
- `tests/Feature/Subscriptions/SubscriptionSecurityTest.php`: `POST webhooks/sms/{provider}` reviewed and pinned (it
  sets delivery statuses and may return a text's own charge; it never confirms a payment or credits purchases).
- `tests/Feature/Platform/SchoolManagementTest.php`: the dashboard no longer has a "pending SMS" section; the test checks
  the recorded SMS figures (all zero) instead.
- `tests/Pest.php` loads `tests/Helpers/Sms.php` and refreshes the database for `Feature/Sms` and `Feature/Storage`.

## Phase 13.1 changes to tests

The confirmed policies changed two Phase 13 behaviours, so tests that relied on the old ones were adjusted. No
assertion about permissions, isolation or payment verification was removed.

- `Sms/WalletAndAllowanceTest`: the carry-over test now sets `carry_over` explicitly; the term-end test runs without
  a policy setting (default) and also checks the expiry is written once; a new test covers expiry after the end date,
  the daily schedule, two schools and `term_ended`. Term 1's dates now include the test dates.
- `Subscriptions/SmsAllowanceTest` (Phase 6): the term's dates now include the test dates (they were in 2025, before
  the test clock, which mattered once the end date counts); "allocates again for a new academic term" expects 500
  (term 2's allowance, term 1's 500 expired) instead of 1000 (carried over), and checks both allowances were given.
- `Storage/StorageQuotaTest`: "a plan without storage is unlimited" replaced by the not-configured test; a trial and
  no-subscription test added; the full-quota test also downloads the stored file.
- `Subscriptions/CapacityAndAddonsTest` (Phase 6) and `Subscriptions/AddonRequestsTest`: the Starter plan's storage is
  configured before a storage add-on is bought; the expected quota is plan storage + add-on (before: the add-on alone).
- Fixtures: `peopleSchools()` gives subscribed schools 100 MB of negotiated storage (`setStorage()`, like
  `setCapacity()`); `configurePlanStorage()` and `storageAllowance()` helpers added. `SchoolConfigurationTest` (logo
  upload) and `ImportExportTest` (Royal's import file, used only to test isolation) give the school a storage
  allowance first, because an upload without one is now refused.
- `Platform/SchoolManagementTest` (older than Phase 13): "searches, filters and sorts schools" created "Zebra
  Academy" with the factory's random school type, so the `type=public` check failed about 1 run in 4 (it failed
  in the 13.1 full suite). Zebra Academy's type is now set to `private`; the assertions are unchanged. Fixed after
  the full suite, at the product owner's request.

## Results

All runs on 2026-12-26, MySQL (MariaDB 10.4) test databases, never the development database.

| Run | Result |
|---|---|
| Phase 13 files (`Feature/Sms`, `Feature/Storage`, `Subscriptions/AddonRequestsTest`) | 56 passed, 834 assertions, 0 failed, 0 errors (1,091 s) |
| Focused regression: the Phase 13 files plus every `Subscriptions` test, `Communication`, payments fulfilment, platform school management and settings, documents, import/export, capacity, school configuration, finance reports | 253 passed, 2,768 assertions, 0 failed, 0 errors (3,254 s) |
| `SmsSecurityTest` and `ListQueriesTest` again after the last dashboard and school-page changes | 5 passed, 230 assertions, 0 failed, 0 errors (296 s) |
| Full suite, `php artisan test --parallel --processes=4` | 804 passed, 8,354 assertions, 0 failed, 0 errors (8 h 35 min, 4 workers) |
| Vitest | 3 files, 17 passed |
| ESLint | 0 errors; 3 warnings, all in files this phase did not touch |
| Prettier, Pint (changed PHP files), `npm run build` | Pass |

Other checks:

- **Migrate and roll back** on a copy of the Phase 12 schema with a seeded wallet (900 credits: 500 allowance,
  200 top-up): migrating back-filled `included_balance` = 500; the CHECK refused a balance of -1; `migrate:rollback
  --step=2` removed the five tables and the new columns and left the wallet unchanged; migrating again restored them.
- **No N+1:** `ListQueriesTest` compares query counts with 2 and 8 rows on ten list pages.
- **Development database:** both migrations applied; `access:sync` added the five permissions and 32 role grants;
  `storage:scan` found no stored files; 35 subscription, billing and finance checksums were unchanged before and after.
  The full suite left it unchanged (row counts of all 124 tables and the 35 checksums compared before and after).
- **Page smoke on the development database:** the real HTTP kernel, with the developer account set on the guard
  and everything rolled back afterwards. All nine school pages (sample-school) and all eleven platform pages returned 200
  with the expected page component. Unknown bulk-send ids and provider routes on a school host returned 404. No password,
  token hash, webhook secret, credential block or encrypted value appeared in any page payload. This is not a browser
  test.

### Phase 13.1 (2026-12-26)

| Run | Result |
|---|---|
| Focused: `WalletAndAllowanceTest`, `SmsAllowanceTest`, `StorageQuotaTest`, `AddonRequestsTest`, `CapacityAndAddonsTest`, `SchoolConfigurationTest` (first run) | 69 passed, 2 errors: two storage tests lowered the storage of a plan in use, which the Phase 6 rule refuses; the fixture now sets negotiated storage instead |
| `StorageQuotaTest`, `NotesAndDocumentsTest`, `ImportExportTest`, `CapacityIntegrationTest`, `ExpensesAndReportsTest` | 35 passed, 693 assertions, 1 error: Royal's import file (isolation fixture) was refused for lack of storage; the test now gives Royal a storage allowance (re-run: passed) |
| Regression A, final code: `Feature/Subscriptions` (plans, trials, lifecycle, plan changes, add-ons, SMS allowance), `Feature/Payments`, `Feature/Storage`, `Feature/Onboarding`, `Platform/SchoolManagementTest` | 244 passed, 2,309 assertions, 0 failed, 0 errors (3,638 s) |
| Regression B, final code: `Feature/Sms` (wallet, sending, delivery, bulk, security), `Feature/Tenancy`, `People/NotesAndDocumentsTest`, `People/ImportExportTest`, `People/CapacityIntegrationTest`, `Finance/ExpensesAndReportsTest` | 136 passed, 1,458 assertions, 0 failed, 0 errors (2,642 s) |
| Full suite, `php artisan test --parallel --processes=4` (2026-12-26 21:50 to 2026-12-27 06:22) | 806 tests: 805 passed, 1 failed, 0 errors, 8,453 assertions (30,696 s). The failure is `Platform/SchoolManagementTest` "searches, filters and sorts schools" (line 47, `type=public` expected 1 school, found 2): the test creates "Zebra Academy" with the factory's random school type, so 1 time in 4 it is also public. The test is older than Phase 13 and was not changed; it passed in regression A |
| `Platform/PlatformSettingsTest` after the `hosts` prop fix (made while the full suite was running) | 16 passed, 67 assertions |
| `Platform/SchoolManagementTest` after the Zebra Academy fixture fix (after the full suite; the full suite was not run again) | 24 passed, 234 assertions, 0 failed, 0 errors (307 s); the fixed test alone then passed 5 separate runs in a row (56 assertions each). No random value reaches its assertions any more |
| Vitest | 3 files, 17 passed |
| ESLint | 0 errors; 3 warnings, all in files Phase 13.1 did not touch (it caught a duplicate `not_configured` badge key during the work, fixed) |
| Prettier, Pint (changed PHP files), `npm run build` | Pass |

- No migration was needed: the expiry policy is a setting (default in `config/sms.php`), and storage uses the existing
  plan and subscription columns. `migrate:status` shows nothing pending, so there was nothing to roll back.
- Development database: row counts of all 124 tables and the 35 subscription, billing, finance, inventory and SMS
  wallet checksums were compared before and after the 13.1 test runs: unchanged (apart from the user's own sign-ins).
  During the full suite the user worked in the development application (plan storage, SMS allowances and prices set
  for all four plans, a school registered and onboarded, the platform logo changed); every change after the
  snapshot matches those audit entries. The test runs wrote nothing to the development database.
- Page smoke on the development database (rolled back): school SMS, storage, add-ons, subscription and settings pages
  and platform SMS settings, storage, plans and school pages return 200; the dev schools show storage "not configured"
  (no plan has storage set), and the SMS policy reads `term_end` (no stored policy value exists on the dev database).

## Limitations

- No real SMS provider adapter exists; real delivery, real webhook formats and signatures, provider rate limits and
  sender-ID registration are untested.
- `sendBulk()` exists in the contract but texts are sent one per job.
- No sandbox or live payment was made for top-ups or add-ons.
- Concurrency protections were not exercised with simultaneous processes.
- No page was checked in a browser.
- Expiry after the end date uses the application timezone (`Africa/Accra`), not a per-school timezone.
