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
| `Sms/WalletAndAllowanceTest` | 7 | Carry-over default and monthly renewals; term-end expiry once, never purchased credits; trial policy; platform adjustments (reason, idempotent key, no overdraft, audit, read-only billing admin); no school route or service path to change a wallet or allowance; top-up only after verified payment, not on redirect or failure, once; ledger consistency, CHECK constraint, `inconsistent()` and the reconciliation page |
| `Sms/SmsSecurityTest` | 4 | School notifications by SMS through the wallet, once, "sent" = accepted; `sms_unavailable` without a provider; no credentials, secrets or ciphertext on any school or platform page; platform pages by permission, dashboard and school page figures; an account in two schools kept apart (wallets, logs, batches, tokens) |
| `Sms/ListQueriesTest` | 1 | Ten school and platform list pages run the same number of queries with 2 and with 8 rows (no N+1) |
| `Storage/StorageQuotaTest` | 6 | Upload recorded once with category, size and uploader; pages without paths or names; private download unchanged; soft-deleted documents keep usage; replaced photo and removed logo free storage; quota refusal removes the written file; storage add-on counts only once paid; suspended subscription falls back to plan storage and keeps files; no plan storage = unlimited even with an add-on; `storage:scan` once without moving files; cross-school isolation, `storage.view`, platform page without paths |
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

## Limitations

- No real SMS provider adapter exists; real delivery, real webhook formats and signatures, provider rate limits and
  sender-ID registration are untested.
- `sendBulk()` exists in the contract but texts are sent one per job.
- No sandbox or live payment was made for top-ups or add-ons.
- Concurrency protections were not exercised with simultaneous processes.
- No page was checked in a browser.
