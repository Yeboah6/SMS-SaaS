# Reports, analytics and audit (Phase 14)

Phase 14 adds a reporting workspace for schools, analytics for the platform, a read-only activity log for schools, a
searchable and exportable platform activity log, and PDF/CSV/Excel exports. It is built on what existed:

- the Phase 10 academic services (`ResultsQuery`, `AttendanceSummary`, `TeacherScope`), the Phase 11 finance and
  inventory reports (`FinanceReports`, `InventoryReports`, extended, not replaced), the Phase 12 delivery log and
  announcements, the Phase 13 SMS wallet (`SmsWalletService`, `SmsPresenter`) and storage (`SchoolStorageUsage`),
  `EntitlementService`, `CapacityService`, `ActiveStudentCounter`;
- the existing audit tables (`school_audit_logs`, `platform_audit_logs`) and `AuditLogger`, with one additive column;
- the existing export helpers (`SpreadsheetWriter` for CSV/XLSX, `SimplePdf` for PDF). **No package was installed.**

No second audit system, no new report tables and no cached copies of figures were created: every report is worked out
from the live records when it is opened.

> **Verification status.**
>
> - Pest feature tests on the MySQL test database open every report of the school workspace (the Phase 11 finance and
>   inventory reports are covered by their own tests plus the new ones listed) and check figures, filters, permissions,
>   tenant isolation and exports for the cases listed in [testing.md](testing.md), against records created in the
>   tests. Not every filter of every report has its own test.
> - The React pages pass ESLint and Prettier and the production build succeeds; **no page was clicked through in a real
>   browser**, and printing was not tried on paper.
> - SaaS revenue was tested with payment rows written as the payment services leave them. **No sandbox or live payment
>   was made, no payment provider was called, and no real webhook was received.**
> - No SMS provider exists; SMS reports were tested with wallet entries and messages created by the existing services.
> - **No test ran two processes at the same time.**
> - **The full test suite was not run for Phase 14 or Phase 14.1** (risk-based testing policy). Only focused and
>   regression runs were made, with exact counts in [testing.md](testing.md#results) and
>   [testing.md](testing.md#phase-141-corrections).
> - Phase 14.1 added tests for the exact figures of fee categories, out of stock and category performance, for CSV,
>   XLSX and PDF exports as files, for every role's report and export access, and for audit-entry protection.

| Document | Contents |
|---|---|
| [inventory.md](inventory.md) | What existed before Phase 14 (reports, exports, audit), and what was reused, extended or added |
| [architecture.md](architecture.md) | Components, the shared result format, the catalogue, scope, the pages |
| [definitions.md](definitions.md) | Every school report: data source, definitions and rules (students, academics, attendance, finance, inventory, staff, communication, management) |
| [platform-analytics.md](platform-analytics.md) | Platform reports, **MRR and ARR rules**, collections, refunds, usage, drill-down |
| [permissions.md](permissions.md) | New permissions, the permission matrix by role, server-side checks, custom roles |
| [audit.md](audit.md) | Audit coverage, immutability, what is never shown, sign-ins, browser and address, the two log pages |
| [exports.md](exports.md) | Formats, contents, limits, temporary files, throttling, auditing |
| [security-and-performance.md](security-and-performance.md) | Tenant isolation, sensitive data, query design, indexes, pagination, caching decision |
| [database.md](database.md) | The one additive migration |
| [testing.md](testing.md) | Test files, what each proves, results, what was not verified |

## Limitations (known and accepted)

- **No queued exports.** Exports are produced during the request and limited to `reports.export_max_rows` rows
  (default 5,000). A larger export is refused with a message asking for a shorter period or a narrower filter. Queued
  exports were not needed for the data sizes expected now; the limit is the safeguard.
- **Phase 11 finance and inventory detail reports are not paginated on screen** (they were built that way in Phase 11
  and are unchanged). Their exports follow the same row limit.
- **Sign-ins are recorded from Phase 14 onwards** (`auth.login` in the school log). Activity before Phase 14 has no
  sign-in entries, and entries before Phase 14 have no browser (`user_agent` is empty).
- **Fee collection is split by fee category only where that is exact.** A payment is allocated to whole invoices, not
  to categories. Phase 14.1 shows per category what was billed on invoices paid in full ("collected") and on invoices
  with nothing paid ("outstanding"). For part-paid invoices it shows the net billed per category and the amount paid
  on them as one total, because the split between categories is not recorded and is not estimated.
- **A renewal payment includes the recurring add-ons it renews**, so collections count it under subscriptions; MRR
  splits plan and add-ons because it is worked out from the agreed prices, not from payments.
- **Staff activity** counts sign-ins and recorded actions from the activity log; it is not a measure of work done.
- Reports read the live records; there is no result cache (see [security-and-performance.md](security-and-performance.md)).

## Upgrading

```bash
php artisan migrate        # adds user_agent to both audit tables and one index
php artisan access:sync    # adds the new permissions (ten in Phase 14, platform.analytics.export in 14.1) and the role defaults
```
