# Architecture

## School side

```
GET /school/reports                 ReportController@index   → ReportCatalogue::directory(user)   → school/reports/directory
GET /school/reports/{report}        ReportController@show    → ReportCatalogue::run(report, scope, filters, page)
GET /school/reports/{report}/export ReportController@export  → ReportCatalogue::run(…, no page) → ReportExporter
GET /school/finance/reports/{r}/export, /school/inventory/reports/{r}/export   (Phase 11 pages, same exporter)
GET /school/audit                   AuditController@index    → SchoolAuditTrail
GET /school/audit/export            AuditController@export   → SchoolAuditTrail::export → SpreadsheetWriter
```

- **`ReportCatalogue`** lists every school report once: key, category, title, description, the permissions it needs
  (all of `permissions`, and one of `any` when given), the filters it understands (`controls`), its choices, whether it
  is paged, and the service method that produces it. It also lists pages that already exist elsewhere (Phase 10
  academic reports, the student profile, every finance and inventory report) so the directory is one place to start.
- **`ReportScope`** answers "what may this user see": school-wide, or only the classes and streams they teach
  (`TeacherScope`), with a separate rule for student lists (`StudentReach`, as on the student pages since Phase 12).
  Services apply it to their queries (`classes()`, `enrolments()`), never after loading.
- **Report services** (`StudentReports`, `AcademicPerformanceReports`, `AttendanceReports`, `StaffReports`,
  `CommunicationReports`, `ManagementOverview`, and the extended `FinanceReports`/`InventoryReports`) each return a
  result in the shared format below. They run in the school context: every Eloquent query is filtered by
  `school_id` by the `SchoolScope` global scope, and every `DB::table` query names `school_id` explicitly.
- **`ReportController`** validates the filters against the current school (`Rule::exists(...)->where('school_id', …)`)
  and against the teacher's classes before running anything.

## Platform side

```
GET /platform/analytics                  AnalyticsController@index  → PlatformAnalytics::headline + directory
GET /platform/analytics/{report}         AnalyticsController@show   → PlatformAnalytics::run
GET /platform/analytics/{report}/export  AnalyticsController@export → ReportExporter
GET /platform/activity                   ActivityController         → PlatformActivityService
GET /platform/activity/export            ActivityController@export  → SpreadsheetWriter
GET /platform                            DashboardController        → mrrSummary (billing access) + active students
```

`PlatformAnalytics` refuses to run outside the platform context (`SchoolContext::isPlatform()`), so it can never be
called from a school request.

## The shared result format

Every report (school, finance, inventory, platform) returns the same array, which the page, the PDF and the
spreadsheets all read. The screen and the export therefore show the same figures.

| Key | Meaning |
|---|---|
| `columns` | `[{key, label, type}]`; type is `text`, `number`, `percent`, `money`, `date`, `datetime` or `status` |
| `rows` | One array per row; optional `link` (drill-down, put on the first text column) and `strong` |
| `totals` | Optional totals row, same keys as the columns |
| `summary` | Headline chips `[{label, value}]` (values already formatted) |
| `period` | `{from, to, label}` (Phase 11 reports: `{from, to}` or `{year}`) |
| `scope` | What the figures cover, e.g. "Whole school" or "Only the classes and streams you teach" |
| `chart` | Optional `{type: bar|line, x, series: [{key, label}], money?}` drawn from the rows on screen |
| `notes` | Definitions and caveats shown under the table and printed in the export |
| `pagination` | `{currentPage, lastPage, from, to, total}` for paged reports |

Money values are decimal strings (never floats) and are formatted with the school's currency (or, on the platform,
the currency of each row; currencies are never added together or converted).

## Pages (React, JavaScript)

| Page | File |
|---|---|
| School report directory (search, categories) | `resources/js/pages/school/reports/directory.jsx` |
| School report (filters, summary, chart, table, notes, pagination, print, export) | `resources/js/pages/school/reports/workspace.jsx` |
| Finance and inventory report (Phase 11 page, now with export and the shared view) | `resources/js/pages/school/reports/show.jsx` |
| School activity log | `resources/js/pages/school/audit/index.jsx` |
| Platform analytics and report | `resources/js/pages/platform/analytics/index.jsx`, `show.jsx` |
| Platform activity log | `resources/js/pages/platform/activity/index.jsx` |
| Shared report view (cells, summary, chart, table, notes, export buttons, loading and error states) | `resources/js/components/reports/report-view.jsx` |
| Shared activity table | `resources/js/components/audit/activity-table.jsx` |

Navigation: "Reports and analytics" (`reports.view`) and "Activity log" (`audit.view`) in the school menu,
"Analytics" (`platform.analytics.view`) in the platform menu. The menu only hides links; every route checks its
permission on the server.

States: loading (the table dims and a polite live region announces it), empty ("Nothing to report"), filter errors
(shown above the table), no reports available for the role. Print uses the browser's print with the filters hidden.
