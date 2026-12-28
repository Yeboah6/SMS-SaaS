# Concurrency verification (Phase 15)

These checks were run with **independent PHP processes**, each booting the application and holding its own MySQL
connection, started together against one database. They are not sequential tests that imitate concurrency.

## How it works

`tests/Concurrency/race.php` (driven by `tests/Concurrency/run.sh`) is not part of the Pest suite:

1. `reset` empties every table of the test database (the migrations table is kept).
2. `setup <scenario>` builds the fixture with the same helpers the feature tests use and saves its ids.
3. `work <scenario> <n> <start>`: each worker process boots the application, loads what it needs, then waits for a
   shared start time and performs one operation through the real service (the same code the controllers call). It
   prints whether the operation succeeded or why it was refused, and how long after the start time it began.
4. `check <scenario>` reads the database and prints the facts to compare with the expected result.

Safety: the script refuses to run unless `DB_DATABASE` names a database ending in `_testing` and the connection really
uses it. Files go to a temporary directory, mail to the array mailer, logs nowhere, and payment and SMS providers are the
test fakes. The runs used `sms_saas_p12b_testing`.

```
DB_DATABASE=sms_saas_p12b_testing bash tests/Concurrency/run.sh capacity 8
```

Every worker in every run began within 0.06 s of the shared start time (most within 0.02 s), while each operation took
from 0.1 s to several seconds, so the operations really overlapped in the database. Machine: Windows 10, PHP 8 CLI,
MariaDB 10.4 (XAMPP), one database server shared by all workers.

## Scenarios and results

"Refused" means the service raised its normal validation message, exactly as a user would see it.

| Scenario | Set-up | Workers (at once) | Expected | Result |
|---|---|---|---|---|
| `capacity`: last student places | Capacity 2, eight applicants | 8 × `EnrolmentService::enrol` | Exactly 2 enrolled | **Pass** (2 runs): 2 enrolled, 6 refused ("reached its permitted capacity of 2"); active count 2 |
| `sms-wallet`: SMS charges | 3 credits; six queued one-credit texts, two of them sent by two workers each | 8 × `SmsSender::send` | 3 charged, the rest skipped, none charged twice, balance never negative | **Pass** (2 runs): 3 submitted and charged once each, 3 skipped ("Not enough SMS credits"), balance 0, 3 ledger entries, wallet check consistent |
| `stock`: inventory sales | 3 exercise books in stock | 8 × `SaleService::sell` of one book | 3 sales, 0 left, ledger exact | **Pass** (3 runs): 3 sales, 0 on hand, ledger −3. Refused workers got "Only 0 piece(s) … in stock", except in the run made while migrations overloaded the server, where 5 hit MySQL's lock wait timeout instead (issue P15-10; still no extra sale) |
| `refund`: fee refunds | One confirmed 500.00 cash payment | 8 × `FeePaymentService::refund` of 500.00 | One refund | **Pass** (2 runs): 1 refund of 500.00, 7 refused ("Only a confirmed payment can be refunded"); payment and allocations refunded 500.00 once; invoice paid back to 0.00 |
| `approval`: approval decisions | One pending discount requested by the accountant | 4 × approve (proprietor), 4 × reject (headteacher) | Exactly one decision | **Pass** (2 runs): 1 decision, 7 refused ("already been decided"), 1 audit entry |
| `revoke`: revocations | One approved discount | 8 × `ReductionService::revoke` | Exactly one revocation | **Failed before the fix**: 8 of 8 succeeded, 8 audit entries (issue P15-08). **Pass after the fix**: 1 succeeded, 7 refused, 1 audit entry |
| `expense-edit`: edit against approval | A pending 420.00 expense recorded by the accountant | 4 × approve (proprietor), 4 × change the amount to 999.00 (accountant) | An approved expense keeps the amount that was approved | **Failed before the fix** (3 of 3 runs): approved at 420.00 (approval audit), then changed to 999.00 by 4 edits after the approval (issue P15-07). **Pass after the fix** (2 runs): edits refused, 420.00 approved and kept |
| `discount-edit`: edit against approval | A pending 10% discount requested by the accountant | 4 × approve, 4 × change the value to 50% | An approved discount keeps the value that was approved | **Failed before the fix** (3 of 3 runs): approved, then 50% after 4 edits (P15-07). **Pass after the fix** (2 runs): edits refused, 10% kept |
| `storage`: storage quota | Quota 1 MB (1,048,576 bytes) | 8 × 300 KB uploads through `SchoolStorageUsage::store` | At most 3 stored, no file left behind | **Pass** (2 runs): 3 stored (921,600 bytes), 5 refused ("storage is full"), 3 records and 3 files on disk |
| `webhook`: duplicate payment notification | A pending SaaS invoice; checkout started at Paystack (fake provider API) | 4 × the same signed `charge.success` webhook, 4 × the return-page verification | One payment, one receipt, one period, nothing credited twice | **Pass** (3 runs): before, payment pending, 0 receipts, 0 periods, subscription pending payment; after, 1 successful payment, 1 webhook event, 1 receipt, 1 subscription period, subscription active, invoice paid |
| `allocation`: payment allocation and duplicate references | One 500.00 invoice | 8 × cash 300.00, 4 × mobile money 50.00 with one transaction reference | Allocations never exceed the invoice; one payment per reference; unique receipt numbers | **Pass** (2 runs): 300.00 cash and 50.00 mobile money recorded (350.00 allocated = 350.00 paid); 7 cash payments refused as overpayments; 3 duplicate references refused; receipt numbers unique |

## What this does and does not show

- It shows that the row locks and unique keys hold when separate processes really meet in the database, for the
  operations above, on MariaDB 10.4.
- It does not measure throughput or behaviour under sustained load, and it does not cover every write path: the other
  locked operations rely on the same pattern but were not raced.
- Webhook and payment verification ran against the fake Paystack API used by the feature tests, not a sandbox.

The script is `tests/Concurrency/race.php` with its driver `run.sh`. The results above are transcribed from the raw output
of each run, which was not added to the repository.
