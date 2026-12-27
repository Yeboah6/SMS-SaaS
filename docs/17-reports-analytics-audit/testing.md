# Testing (Phase 14)

## Mocked versus real

| Area | How it was tested | Real-world verification |
|---|---|---|
| School reports | Pest feature tests on the MySQL test database; every figure checked against records the test created through the existing services (registers, marks, published results, fee payments, refunds, stock, SMS wallet) | Read-only smoke run of all 41 school reports and 17 platform reports against the development database (inside a transaction that was rolled back); figures there were not checked by hand |
| SaaS revenue (MRR, ARR, collections, refunds) | Subscriptions set up with the Phase 6 helpers; payment rows written as the Phase 7 payment services leave them (each with its billing request and the invoice the observer issues) | **None.** No sandbox or live payment, no provider call, no real webhook |
| SMS reports | Wallet entries and messages created by the existing Phase 13 services | **None.** No SMS provider exists; no SMS was sent |
| Exports | CSV and XLSX read back with `SpreadsheetReader` (XLSX also opened as a ZIP package); PDF parsed structurally (cross-reference, trailer, page tree, stream lengths) and its text compared with the screen (Phase 14.1) | Files were not opened in Excel or a PDF viewer; nothing was printed |
| Pages | Inertia responses (component and props) in feature tests; ESLint, Prettier, Vitest, production build | **Not clicked through in a browser** |
| Concurrency | Not applicable to reports (read-only); export throttling is route middleware | **No test ran two processes at the same time** |

## New test files

All three are listed in `tests/Pest.php` under `RefreshDatabase` (`Feature/Reports`, `Feature/Audit`; `Feature/Platform`
was already there). Global helpers are prefixed `p14` so they cannot clash with other files.

### `tests/Feature/Reports/ReportWorkspaceTest.php` (15 tests)

Fixture: `financeSchools()` (two schools, fixed date 2027-01-15). Helpers: `p14Report()` (runs a report through
`ReportCatalogue` in the school context, as the controller does), `p14Download()` (reads an export back),
`p14CustomRoleUser()` (a custom role created through `RoleManagementService`, linked to a staff record),
`p14Registers()` (four registers taken through `StudentAttendanceService`).

| Test | Proves |
|---|---|
| lists only the reports each role may open | The proprietor's directory holds reports of every category; the admissions officer sees student reports but not attendance, academic, finance, staff or SMS ones; the accountant sees finance reports but not student or staff ones; a teacher (no `reports.view`) gets 403 for the workspace and for a report |
| refuses a report the user may not open, and unknown reports | The admissions officer opens the student population report with no export formats, gets 403 for an attendance report and for an export; an unknown report key is 404 |
| opens every report of every category for the proprietor | Every report in the catalogue opens with columns, rows and scope, and offers CSV, Excel and PDF |
| refuses filter ids that belong to another school | A class, academic year, examination or term of the other school is a validation error; so are an unknown status value and an end date before the start date |
| counts students of the current school only, by status and gender | Population and by-class totals are 3 (the other school's student is never counted) |
| limits a teacher with a custom role to the classes they teach | A teacher with a custom role (`reports.view`, `reports.attendance.view`, `attendance.view`) sees only Basic 2 with the scope "Only the classes and streams you teach"; another class by id is refused with "Choose one of the classes you teach."; staff and finance reports and the activity log are 403 |
| works out attendance rates from the registers taken | Basic 2: 2 registers, 1 present, 1 absent, rate 50 %; nobody is listed as frequently absent below the minimum number of marks, and lowering it lists exactly the two absent students |
| follows the examination grading system and ranks only complete published results | Nothing is reported before publication; grade bands come from the school's grading system (A1 1, F9 1, B2 0); top students ranked 1 and 2; subject results counted |
| keeps fee refunds awaiting the provider out of the money collected | Completed refund GHS 100.00 deducted, provider refund GHS 200.00 awaiting and not deducted; collection-trend net 700.00; payment methods received 800.00, refunded 100.00, net 700.00; no SaaS `payments` row is created by school fees |
| shows included and purchased SMS credits separately, and storage without a quota as not configured | Balance 65 = included 40 + purchased 25; the other school's wallet is never read; storage without a quota shows "Not configured" and the note says it is never unlimited |
| shows no contact details or message contents in staff and communication reports | A staff member's name appears but not their e-mail address or phone number; the delivery log has no message body column |
| paginates long reports on screen and exports every row up to the limit | Page 2 of 2-per-page pagination with correct totals; the export holds every row; above `reports.export_max_rows` the export is refused |
| exports the report on screen as CSV, Excel and PDF, and records each export without its figures | CSV has the title, school, scope and headings; XLSX has the title; PDF is a PDF with `Cache-Control: no-store`; an unknown format is refused; three `reports.exported` entries (format, report, rows, filters) without figures, none in the other school's log |
| exports finance and inventory reports only with reports.export | The proprietor exports finance (CSV) and inventory (PDF) reports; the bursar sees the finance report with no export formats and gets 403 on export |
| runs each report in a fixed number of queries, however many students there are | Three reports run in the same number of queries before and after adding six students and six staff (no N+1) |

### `tests/Feature/Audit/SchoolAuditTest.php` (7 tests)

Fixture: `peopleSchools()`. Helpers: `p14Audit()` (an entry written through `AuditLogger`), `p14AuditUser()` (a custom
role).

| Test | Proves |
|---|---|
| shows the school its own activity only, to holders of audit.view | The proprietor sees the school's entries and can export; searching for the other school's entry finds nothing; people from the other school are not in the person filter; the school administrator reads but cannot export; the admissions officer and a teacher get 403 |
| leaves finance, inventory and subscription entries out for users without those permissions | A custom role with only `audit.view` sees no finance, inventory or subscription entries or categories, and asking for the finance category is a validation error; the proprietor sees the finance entry |
| never shows passwords, tokens, secrets or message contents | `password`, `reset_token`, `api_secret` and a message `body` are left out of the entry and of the whole page; `reason` is kept |
| records the browser, the address and school sign-ins | Signing in on the school's address writes `auth.login` with the browser and IP address to that school's log only, shown as "Firefox on Windows"; a platform sign-in goes to the platform log with the browser |
| cannot change or delete an entry | Saving or deleting a school entry throws and the entry is unchanged; there is no route to update or delete one (404/405) |
| filters by person and date, and refuses a person from another school | Person and start-date filters; a person from the other school and an end date before the start date are validation errors |
| exports the filtered log with audit.export, within the limit, and records the export | The CSV has the school name, the headings and only the filtered entries of this school; XLSX works; the school administrator gets 403; above the row limit the export is refused; two `audit.exported` entries with format and filters |

### `tests/Feature/Platform/PlatformAnalyticsTest.php` (10 tests)

Helpers: `p14Payment()` (a SaaS payment with its billing request and the invoice `BillingActionObserver` issues, as
the payment services leave them; no provider is called), `p14Refund()`, `p14SetSubscription()`, `p14Analytics()`,
`p14Mrr()`.

| Test | Proves |
|---|---|
| works out MRR and ARR from the agreed prices of running subscriptions only | Monthly 300.00 plus termly 800.00 ÷ `termly_months`; ARR = MRR × 12; past due still counted and shown as at risk; a trial adds nothing; a subscription without an agreed price is counted as unpriced, never estimated; the report's notes give the ARR definition |
| adds active recurring add-ons to MRR only once they are paid for | A requested capacity add-on adds nothing; once paid, MRR is 300.00 + 2 × 40.00 = 380.00 |
| counts confirmed SaaS payments by purpose, less processed refunds, and nothing else | November: 4 confirmed payments; subscriptions 1100.00, recurring add-ons 50.00, one-time 20.00; processed refunds 800.00; net 370.00; 2 failed or cancelled; the pending payment and the pending refund are not counted; webhook deliveries (including a retry) add nothing; December: a processed refund only, net −5.00; the page shows the same net; revenue by plan: Starter, Monthly, 2 payments, gross 1100.00, refunded 800.00, net 300.00 |
| reads no school fee or other school records for SaaS revenue | The six revenue reports query `payments` and never `fee_payments`, `fee_invoices`, `fee_refunds` or `students` |
| shows revenue only to users with billing access and never lets school users in | Support administrator 403; sales administrator opens analytics without revenue (no MRR, no revenue category, 403 on revenue reports, their export and SMS usage); billing administrator sees MRR 300.00; unknown report 404; bad date range refused; a school proprietor gets 403; analytics on a school address is 404 |
| shows usage as counts per school, with the audited school page as the only drill-down | The usage row holds counts (1 student, storage "Not configured") and links to the existing platform school page (which already records a view of its detailed sections in the platform log); no student name appears |
| replaces the dashboard placeholders with real recurring revenue and active students | Dashboard MRR 300.00 with 1 counted subscription and 0 active students; no `pending` section; `revenue` is null for a support administrator |
| exports analytics reports and records each export | CSV with title, scope and the Starter/Monthly/GHS row; PDF; two `platform.analytics.exported` entries without figures |
| exports the platform activity log only with platform.activity.export, and records the export | CSV with the headings, the suspension reason and the school; the SaaS administrator sees the school and person filters but cannot export (403); above the row limit the export is refused; one `platform.activity.exported` entry |
| keeps the usage report to a fixed number of queries as schools are added | Two usage reports run in the same number of queries with 2 and with 5 subscribed schools |

## Earlier tests changed

- `tests/Feature/Platform/SchoolManagementTest.php` ("shows the dashboard with real school counts …"): Phase 14 replaces
  the dashboard's "pending" revenue and student sections with real figures. The test no longer expects
  `pending.revenue.available` / `pending.students.available` to be false and no longer expects `revenue` to be missing;
  it now expects no `pending` section, `revenue` exactly `{currencies: [], counted: 0, unpriced: 0}` (no running
  subscription in that fixture) and 0 active students in 0 schools. Every other assertion is unchanged; `mrr` must still
  be missing.
- `tests/Feature/Schema/MigrationsTest.php` (rollback and re-run): also checks that `user_agent` is back on both audit
  tables after re-migrating. Nothing removed.
- `tests/Pest.php`: `Feature/Reports` and `Feature/Audit` added to the `RefreshDatabase` folders.

## Results

Focused runs on the MySQL test databases (2026-12-27). **These are focused runs, not a full-suite result.**

| Run | Files | Result |
|---|---|---|
| New Phase 14 tests and the two changed earlier tests | `Reports/ReportWorkspaceTest`, `Audit/SchoolAuditTest`, `Platform/PlatformAnalyticsTest`, `Platform/SchoolManagementTest`, `Schema/MigrationsTest` | **60 tests, 60 passed, 1,459 assertions** |
| Regression set for the areas Phase 14 touched | `Platform/ActivityLogTest`, `Platform/PlatformSecurityTest`, `Access/PlatformAccessTest`, `Access/SchoolRolesTest`, `Access/ProvisioningAndSeedingTest`, `Access/AuthenticationTest`, `Auth/AuthenticationTest`, `FoundationTest`, `Finance/ExpensesAndReportsTest`, `Finance/FinanceAuthorizationTest`, `Finance/FeePaymentsTest`, `Inventory/InventoryTest`, `People/ImportExportTest`, `Subscriptions/CapacityAndAddonsTest`, `Subscriptions/SubscriptionSecurityTest`, `Tenancy/RouteIsolationTest`, `Academics/AcademicHttpTest` | **195 tests, 195 passed, 2,252 assertions** |
| Extra regression A: tenant isolation, access, audit, portal security | `Tenancy/DatabaseIsolationTest`, `Tenancy/SchoolContextTest`, `Tenancy/TenantResolverTest`, `Tenancy/StorageAndJobsTest`, `Access/AuditTest`, `Access/ContextIsolationTest`, `Access/TenantRoleIsolationTest`, `Access/MembershipTest`, `Access/RoleAssignmentPolicyTest`, `Platform/PlatformUserManagementTest`, `Portal/PortalSecurityTest` | **128 tests, 128 passed, 725 assertions** |
| Extra regression B: entitlements (refactored `fromSubscription`), PDF documents (`SimplePdf`), billing, examinations (`ResultsQuery`) | `Payments/BillingAdministrationTest`, `Storage/StorageQuotaTest`, `Subscriptions/LifecycleTest`, `Subscriptions/PlanChangeTest`, `Subscriptions/TrialTest`, `Subscriptions/AddonRequestsTest`, `Portal/ParentPortalTest`, `Finance/ProviderRefundTest`, `Finance/FeeSetupAndInvoicingTest`, `Academics/ExaminationsTest` | **84 tests, 84 passed, 1,219 assertions** |
| **Total (50 files, no file run twice)** | | **467 tests, 467 passed, 0 failed, 0 errors, 5,655 assertions** |

Fixes made while writing the tests (test fixtures only, no application change): a query-count baseline that started
with no staff (a paginator with no rows skips its row query); SaaS payment fixtures that lacked the billing request
and invoice every payment has (the invoice is now the one `BillingActionObserver` issues); a platform sign-in posted
while still signed in as a school user.

Frontend: ESLint (0 errors; 3 warnings, all in files Phase 14 did not touch), Prettier (all files formatted), Vitest
(3 files, 17 tests passed), `npm run build` (succeeds; chunk-size warning only). Pint: passed on all changed PHP files.

**Full suite: not run for Phase 14.** Under the project's risk-based testing policy (2026-12-27) the complete suite is
kept for major architectural changes, significant changes to shared authentication, authorization or tenancy, major
cross-module integrations, Phase 15 and pre-production verification. Phase 14 is read-only reporting on existing data;
its shared changes are additive (ten new permissions and role defaults, one audit entry on school sign-in, a
`user_agent` column, append-only guards on the audit models, a refactor of `EntitlementService::fromSubscription`
with unchanged behaviour), and each is covered by the regression runs above (regression A and B were added for the shared pieces after
the policy was adopted). A full run was started and stopped
within minutes, with no result, when the policy was adopted. The last full-suite result remains the Phase 13.1
run (806 tests, 805 passed, 1 failed, a random fixture since fixed). The full suite is due in Phase 15.

## Not verified

- No page was opened in a browser; printing was not tried; exported files were not opened in Excel or a PDF viewer.
- No sandbox or live payment, provider call or webhook; no SMS provider.
- No test ran concurrent processes (throttling and export limits were tested one request at a time).
- Large-volume performance was checked only as constant query counts on small fixtures, not timed on large data.
- Not every filter of every workspace report has its own test; each report is opened once with its default filters.
  (Phase 14.1 added filter tests for fee categories, out of stock, category performance and the exported reports.)

## Phase 14.1 corrections

### New test files

| File | Tests | Proves |
|---|---|---|
| `tests/Feature/Reports/ReportPermissionsTest.php` | 6 | **School matrix:** for each of nine system roles, the exact set of 15 endpoints (each report area, workspace, finance and inventory exports, activity log and its export) that returns 200, and 403 for the rest. **Platform matrix:** the same for five platform roles over eight endpoints (analytics, growth, revenue, SMS usage, two exports, activity log, activity export). **View without export:** the SaaS Administrator views but gets 403 for every export format, has no export buttons and leaves no audit entry; the Billing Administrator exports; a direct grant of `platform.analytics.export` to a Sales Administrator exports growth but still not revenue; neither analytics export permission opens the activity-log export. **Custom roles:** each report permission works on its own, and an exporter-only role exports nothing. **Teacher scope:** a teacher's custom role sees only the classes taught, another class is refused, and there is no export without `reports.export`. **Tenant-role isolation:** Royal's proprietor (a teacher at Bright) is refused Bright's reports; a school owner is refused on the platform; a Super Admin who is not a member is refused a school's reports |
| `tests/Feature/Reports/ReportCalculationsTest.php` | 3 | **Fee categories:** exact figures per category (invoices, billed, collected, outstanding, part-paid) and totals, with the summary. It also proves that a cancelled invoice and a reversed payment are left out or taken off, the term, year and class filters, Royal's records kept apart, Royal's ids refused, and the page showing the same rows with the "Billed for …" period. **Out of stock:** zero against positive stock, never-stocked and inactive items, a sale and a write-off to zero, a correction and a restock bringing items back, the category filter, and Royal kept apart. **Category performance:** weighted average cost across two receipts, cost of goods sold at the recorded unit cost, a voided sale left out, damaged write-offs, stock value, and the period boundaries (December against January), with exact money values |
| `tests/Feature/Reports/ExportIntegrityTest.php` | 5 | CSV, XLSX and PDF checked as files (see [exports.md](exports.md#integrity-checks-phase-141)): the metadata, period, filters, the school's brand colour and name, rows equal to the screen, no other school's figures, unauthorised users refused in every format, and the 5,000-row limit with a report of exactly the limit allowed |
| `tests/Feature/Audit/AuditProtectionTest.php` | 6 | 14 bulk write paths refused on both audit models with rows unchanged; single-entry change and delete refused; AuditLogger still records; no audit/activity route accepts anything but GET/HEAD (PUT, PATCH, POST and DELETE give 404/405); a scan of the application code finds no write to the audit tables outside AuditLogger and no raw SQL change; the database links (RESTRICT, SET NULL) are as documented |

### Application bug found by the new tests

`SpreadsheetReader` removed a UTF-8 byte-order mark from the first cell only **after** parsing. A quoted first cell, as
PHP and Excel write a cell with a space or comma, then came back with its quotes (`"Billing by fee category"`). The
reader now skips the mark before parsing. Student imports use the same reader and were rerun
(`People/ImportExportTest`, `People/CapacityIntegrationTest`).

### Results (focused runs only, MySQL test databases)

| Run | Files | Result |
|---|---|---|
| New 14.1 tests, first run | 4 files | 20 tests: 12 passed, 2 failed, 6 errors. Causes: four test mistakes (`status()` on a file response, JSON pluck in SQL, the limit in the expected message, an ambiguous column) and the reader bug above |
| New 14.1 tests after the fixes | `AuditProtectionTest`, `ReportPermissionsTest`, `ExportIntegrityTest` | **17 tests, 17 passed, 390 assertions** |
| Regression 1: reporting, audit, platform, access, tenant isolation | `Reports/ReportWorkspaceTest`, `Audit/SchoolAuditTest`, `Platform/PlatformAnalyticsTest`, `Platform/ActivityLogTest`, `Platform/PlatformSecurityTest`, `Access/ProvisioningAndSeedingTest`, `Access/SchoolRolesTest`, `Access/AuditTest`, `Access/TenantRoleIsolationTest`, `Access/ContextIsolationTest`, `Access/PlatformAccessTest`, `Tenancy/RouteIsolationTest`, `Tenancy/DatabaseIsolationTest` | **177 tests, 177 passed, 1,583 assertions** |
| Regression 1, CSV readers rerun after the reader fix | `ReportWorkspaceTest`, `SchoolAuditTest`, `PlatformAnalyticsTest` | 32 tests, 32 passed, 1,021 assertions (a repeat, not added to the total) |
| Regression 2: calculations, finance, inventory, import, portal, platform users | `Reports/ReportCalculationsTest`, `Finance/ExpensesAndReportsTest`, `Finance/FinanceAuthorizationTest`, `Finance/FeePaymentsTest`, `Finance/ProviderRefundTest`, `Finance/FeeSetupAndInvoicingTest`, `Inventory/InventoryTest`, `People/ImportExportTest`, `People/CapacityIntegrationTest`, `Portal/PortalSecurityTest`, `Platform/SchoolManagementTest`, `Platform/PlatformUserManagementTest`, `Access/RoleAssignmentPolicyTest` | **126 tests, 126 passed, 2,154 assertions** |
| **Total (29 files, final runs, no repeats)** | | **320 tests, 320 passed, 0 failed, 0 errors, 4,127 assertions** |

Pint passed on every changed PHP file. ESLint reported 0 errors and 3 warnings, the same three in files Phase 14.1 did
not touch. Prettier passed on all files, Vitest passed (3 files, 17 tests) and `npm run build` succeeded with the
chunk-size warning only. No JavaScript changed in Phase 14.1.

**Full suite: not run for Phase 14.1.** Under the testing policy, the changes are a new permission, extra checks on
existing routes, an append-only query builder on two models, filter validation, one report's columns and the CSV
reader's handling of the byte-order mark. Each is covered by the runs above. The full suite is due in Phase 15.

