# Inventory before Phase 14

The review below was made before any Phase 14 code was written. It records what already existed, so that nothing was
built twice.

## Reports that existed

| Where | What | Phase | Phase 14 decision |
|---|---|---|---|
| `/school/academic-reports` (`AcademicReportController`) | Six reports: student attendance, staff attendance, performance of a published examination, promotions, teaching load, timetable coverage | 10 | **Kept as they are** and linked from the new workspace (academics and staff categories). The new academic and attendance reports reuse the same services (`ResultsQuery`, `AttendanceSummary`, `TeacherScope`). |
| `/school/finance/reports` (`FinanceReports`) | Ten reports: fee collection, outstanding, defaulters, payment history, discounts and scholarships, expenses, income and expenditure, daily cash, annual collection, student statements | 11 / 11.1 | **Extended** with four types: fee categories, collection trend, payment methods, refunds. Export added. |
| `/school/inventory/reports` (`InventoryReports`) | Nine reports: stock levels, low stock, valuation, movements, purchases, sales, sales by item, write-offs, supplier purchases | 11 | **Extended** with out-of-stock and category performance. Export added. |
| `/school/finance` (`FinanceDashboard`) | Finance dashboard | 11 | Unchanged. |
| `/platform` (`DashboardController`) | Platform dashboard, with two **"pending" placeholders** (revenue and active students) | 4–13 | **Placeholders replaced** with real MRR/ARR (billing access only) and active students. |
| `/platform/activity` (`ActivityController`, `PlatformActivityService`) | Platform activity log: search, category, dates | 4 | **Extended**: person and school filters, browser, more categories, export. |
| SMS and storage pages | Wallet, ledger, messages, storage usage | 13 | Unchanged; the communication reports reuse `SmsWalletService`, `SmsPresenter`, `SchoolStorageUsage`. |
| Student profile | A student's attendance, results, report cards, enrolments | 9–10 | Linked from the academics category ("Individual student history"). |

There was **no school activity log page**: school audit entries were written (`school_audit_logs`) but could not be
read by the school.

## Exports that existed

- Students list: CSV and XLSX through `SpreadsheetWriter` (audited as `students.exported`). Unchanged.
- PDFs through `SimplePdf`: receipts, invoices, statements, report cards. Unchanged (`SimplePdf` gained an optional
  landscape page and two helpers; existing documents are still portrait).

## Audit that existed

- `AuditLogger` writing to `school_audit_logs` (school context) or `platform_audit_logs` (platform context); 204
  distinct action names across the code.
- Secrets were already removed from metadata when written (`AuditLogger::sanitise`).
- Neither table recorded the browser; neither model prevented updates or deletes; school sign-ins were not recorded.

## What Phase 14 added

| Added | Reuses |
|---|---|
| School reporting workspace (`ReportCatalogue`, `ReportController`, 41 reports in 8 categories) | Every report service below |
| `StudentReports`, `AcademicPerformanceReports`, `AttendanceReports`, `StaffReports`, `CommunicationReports`, `ManagementOverview` | `ActiveStudentCounter`, `CapacityService`, `ResultsQuery`, `AttendanceSummary`, `TeacherScope`, `SmsWalletService`, `SmsPresenter`, `SchoolStorageUsage`, `FinanceReports`, `InventoryReports` |
| `ReportScope` (what the user may see: school-wide or their classes) | `TeacherScope`, `StudentReach` |
| `ReportExporter` (PDF/CSV/XLSX of any result) | `SimplePdf`, `SpreadsheetWriter` |
| School activity log (`SchoolAuditTrail`, `AuditController`) | `school_audit_logs`, `AuditLogger` |
| `AuditPresenter` (labels, record, details, browser; shared by both logs) | — |
| Platform analytics (`PlatformAnalytics`, `AnalyticsController`, 17 reports in 5 categories) | `EntitlementService` (new batched `fromSubscriptions`), `ActiveStudentCounter` (new `activeCountsBySchool`) |
