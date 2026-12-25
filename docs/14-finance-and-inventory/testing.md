# Testing

## Running the tests

```bash
php artisan test tests/Feature/Finance tests/Feature/Inventory   # Phase 11 only
php artisan test --parallel --processes=4                        # whole suite
npm test                                                         # Vitest
npm run lint                                                     # ESLint
```

The Pest suite runs against the MySQL database `sms_saas_testing` (`_test_1` to `_test_4` in parallel runs). MySQL
(MariaDB 10.4 in development) is needed because the composite tenant foreign keys, the billing-key and open-award
unique indexes, the unsigned stock column and the row locks of this phase must be checked on the real engine.

## Test files

`tests/Feature/Finance` (8 files, 60 tests) and `tests/Feature/Inventory` (1 file, 11 tests), with helpers in
`tests/Helpers/Finance.php`. Phase 11 added 53 of these tests and Phase 11.1 added 18 (see
[Phase 11.1](#phase-111-independent-approval-and-provider-refunds) below). The coverage of each file is listed in
[the project testing guide](../08-testing/testing.md#phase-11-finance-and-inventory-tests-pest-testsfeaturefinance-testsfeatureinventory).

The tests call the real services, controllers, middleware and database. Figures in the report tests are worked out by
hand from the fixtures and compared with what the reports return. Every area is checked for its permission and for
another school's records (404). The provider APIs are faked with `Http::fake`; webhooks are signed with the test
secret the way Paystack signs them.

Concurrency is checked in two ways inside the test process: the query log shows that a sale takes `FOR UPDATE` locks
on the item rows, and a direct `UPDATE` that would take stock below zero is refused by the unsigned column. No two
requests were run at the same moment against each other.

## Earlier tests changed in Phase 11

Each change is explained in a comment in the test:

- `tests/Feature/Schema/MigrationsTest.php`:
  - expects the 25 new tables;
  - `fee_invoices`, `fee_payments` and `expenses` came off the "future-phase tables" list, because this phase builds
    them;
  - the test now refuses the designed names this phase replaced (`payment_allocations`, `payment_receipts`, `books`,
    `book_stock` and others), so no competing table can appear;
  - the rollback check covers the new tables;
  - five more library table names must not exist.
- `tests/Feature/Subscriptions/SubscriptionSecurityTest.php`: the test lists every route whose address mentions
  payments and asks for new ones to be reviewed and added. The 13 school-fee payment routes were reviewed and added.
  None of them confirms a SaaS payment or changes a subscription.
- `tests/Feature/Access/RoleAssignmentPolicyTest.php`: the School Administrator no longer sees the Inventory Officer
  role as assignable, because the role now holds `inventory.*` permissions the administrator lacks. The test also
  asserts that the Inventory Officer and Accountant roles are **not** assignable by the administrator.
- `tests/Pest.php` loads `tests/Helpers/Finance.php` and refreshes the database for the two new folders.

No permission was widened and no assertion was removed to make a test pass.

## Results

| Run | Tests | Result |
|---|---|---|
| `FeeSetupAndInvoicingTest` | 10 | 9 passed. One test read a model outside a school context; the test was corrected. Rerun passed |
| `FeePaymentsTest` | 10 | 8 passed. The statement put a same-day refund and reversal in the wrong order (fixed below). One test read allocations outside a school context (test corrected). Both reran and passed |
| `ReductionsTest` | 5 | 4 passed. The scholarship page returned 500 (fixed below). Rerun passed |
| `OnlineFeePaymentsTest` | 6 | 5 passed. The test expected the amount as a number, but Phase 7 sends it as a string. Test corrected; rerun passed |
| `ExpensesAndReportsTest` | 6 | 4 passed. The tests used the wrong dashboard prop paths, read expenses outside a school context and did not order audit rows. All three test mistakes were corrected; both tests reran and passed |
| `FinanceAuthorizationTest` | 6 | 6 passed |
| `InventoryTest` | 10 | 10 passed |
| `RoleAssignmentPolicyTest`, plus the `SubscriptionSecurityTest` route list test | 12 | 12 passed |
| **Full suite**, `php artisan test --parallel --processes=4` (5 h 44 min) | **697** | **697 passed, 0 failed, 0 errors, 6,255 assertions**. 644 tests from Phase 10.1 plus the 53 new ones |

Two of the failures were bugs in the application, and both are fixed:

- **The scholarship page returned 500 on MariaDB.** A query named a column `lines`, which is a reserved word. The
  column is now `applied_lines`.
- **A refund and a reversal recorded on the same day could appear in the wrong order on the student statement.**
  Entries on the same day are now ordered by the time they were recorded.

Other checks:

- **Code style and build.** Pint passed on every new and changed PHP file. ESLint found no errors (the 3 warnings
  were there before this phase). Prettier was clean. Vitest: 13 of 13 passed. `npm run build` succeeded.
- **Rollback on `sms_saas_testing`.** `migrate:rollback --step=3` dropped all 25 tables, and migrating again created
  them again.
- **Development database.** The three migrations ran and `access:sync` added 24 permissions. The 25 new tables are
  empty. The roles in both schools match the defaults. Running the full suite did not write to the development
  database: only the application's permission cache entry changed.

## Phase 11.1: independent approval and provider refunds

### New tests

| File | Tests | What it checks |
|---|---|---|
| `tests/Feature/Finance/IndependentApprovalTest.php` | 9 | Nothing is approved when it is recorded, even by a Proprietor. The person who asked for a discount, award or expense cannot decide on it, through HTTP or by calling the service: this applies to the Proprietor and the Headteacher, and the page says why. A different approver can decide. A request stays pending when its requester is the school's only approver. Someone who edited a request cannot decide on it. Users without the approve permission get 403, and another school's records give 404. A rejected request stays rejected. The audit names the requester, the decider, the decision, the time, the note and the reason. A scholarship's coverage cannot change while it has pending or approved awards |
| `tests/Feature/Finance/ProviderRefundTest.php` | 7 | A refund through the provider is recorded as awaiting the provider and changes no balance, invoice or report. Only an online payment can be refunded this way, the awaiting amount is held against the payment, and a cash refund of an online payment still completes at once. Only staff with the refund permission, in the payment's own school, can confirm or cancel. The provider reference and completion date are validated. A refund is completed exactly once: a second confirmation, a reused provider reference and cancelling a completed refund are refused. Reports, the dashboard and the student statement count the refund only after confirmation |
| `tests/Feature/Finance/OnlineFeePaymentsTest.php` | +1 | End to end: a verified online payment is refunded through the provider and confirmed. No provider refund API is called (`Http::assertNotSent`), and no SaaS payment, invoice, refund, SMS wallet transaction or subscription changes |
| `tests/Feature/Inventory/InventoryTest.php` | +1 | A received purchase's spending is counted once in the finance reports, through its approved expense; its amount is fixed at the purchase total |

`tests/Helpers/Finance.php` gained `onlineFeePayment()`. It records a verified online payment through
`FeePaymentService::receive`, the same path the webhook uses.

### Earlier tests changed in Phase 11.1

These tests relied on the removed self-approval. Each change is explained in a comment in the test, and no
assertion was weakened:

- `ReductionsTest` and `ExpensesAndReportsTest` add a Headteacher, who approves the Proprietor's requests. One
  `ReductionsTest` test now also checks that the Proprietor's own discount stays pending until another approver acts.
- `InventoryTest` expects a received purchase's expense to be pending, recorded by the person who received it.
- `SubscriptionSecurityTest` adds the two new payment routes (refund confirm and cancel) to its reviewed list.
  Neither route touches a SaaS payment or subscription.

### Results

| Run | Tests | Result |
|---|---|---|
| `IndependentApprovalTest`, `ProviderRefundTest` | 16 | 16 passed on the first run |
| The other finance and inventory files (`ReductionsTest`, `ExpensesAndReportsTest`, `FeePaymentsTest`, `FeeSetupAndInvoicingTest`, `FinanceAuthorizationTest`, `OnlineFeePaymentsTest`, `InventoryTest`), `SubscriptionSecurityTest`, `RoleAssignmentPolicyTest` and the Phase 7 `tests/Feature/Payments` folder (billing administration, checkout, fulfilment, webhooks) | 110 | 110 passed on the first run (27 min) |
| **Full suite**, `php artisan test --parallel --processes=4` (6 h 20 min) | **715** | **715 passed, 0 failed, 0 errors, 6,679 assertions**. 697 tests from Phase 11 plus the 18 new ones |

Other checks:

- **Code style and build.** Pint passed on every new and changed PHP file. ESLint found no errors in the changed
  files (the 3 warnings in the whole project are on the registration page and predate this phase). Prettier was
  clean. Vitest: 13 of 13 passed. `npm run build` succeeded.
- **Migration and rollback on `sms_saas_testing`.** The migration ran in 8 s. `migrate:rollback --step=1` removed
  the new columns, indexes and the purchase-expense unique key, and made `refunded_on` required again; it first fills
  an empty `refunded_on` with the refund's creation date, so a rollback cannot fail on a refund still awaiting the
  provider. Migrating again restored everything.
- **Development database.** The migration ran in 10 s. Only the `migrations` table gained a row. Before running it,
  the finance and inventory tables were empty and no two purchases shared an expense, so the new unique key could
  not fail. `CHECKSUM TABLE` gave the same result before and after for all 35 SaaS billing, subscription, SMS
  wallet, finance and inventory tables. The 15 system roles in both schools still match the defaults. No permission
  was added or changed.
- **Development database after the full suite.** The suite did not write to it. The rows added during the run all
  belong to a school ("Hanson School") that the developer account registered through the running dev server between
  01:25 and 01:30, after signing in at 01:13. The existing schools' subscription rows are unchanged, and the system
  roles in all three schools match the defaults.

## Not verified

- **Live providers.** No Paystack or Flutterwave sandbox call, subaccount split or real webhook delivery.
- **Browser.** No page was clicked through in a real browser; layout on phones, printing and the look of the PDFs
  were not checked by eye. The Inertia tests check the server side of each page, not its JavaScript.
- **Load.** No load test; concurrency was checked through locks and constraints, not by parallel requests.
- **Provider refunds (Phase 11.1).** The application does not call a provider refund API, so nothing checks that a
  confirmed refund really happened. Confirming one records a staff member's statement and the provider's reference.
  Neither the Paystack nor the Flutterwave dashboard refund flow was tried.
