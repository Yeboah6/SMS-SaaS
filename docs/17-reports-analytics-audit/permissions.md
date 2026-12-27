# Permissions

Phase 14 added report, export and audit permissions. Phase 14.1 added one more (`platform.analytics.export`) and
wrote down the effective permission of every reporting area below. Nothing else was added. No permission duplicates
an existing one, and no role was given anything broader.

## Effective permissions by area

"Reused" means the permission existed before Phase 14 and keeps its meaning. A report's own permissions are checked
in addition to the area permission. Exporting always needs everything that viewing needs.

| Area | To view | To export | New or reused |
|---|---|---|---|
| Student reports | `reports.view` + `reports.students.view` | + `reports.export` | `reports.view` reused; `reports.students.view`, `reports.export` new (14) |
| Academic reports | `reports.view` + `reports.academics.view` + (`results.view` or `results.publish`) | + `reports.export` | `reports.academics.view` new (14); `results.*` reused |
| Attendance reports | `reports.view` + `reports.attendance.view` + `attendance.view`; staff attendance also `staff_attendance.view` | + `reports.export` | `reports.attendance.view` new (14); `attendance.view`, `staff_attendance.view` reused |
| Financial reports | `finance.reports.view` | + `reports.export` | Both reused (Phase 11; `reports.export` from 14) |
| Inventory reports | `inventory.reports.view` | + `reports.export` | Both reused (Phase 11; `reports.export` from 14) |
| Staff reports | `reports.view` + `reports.staff.view`; staff activity also `audit.view`; staff attendance also `staff_attendance.view` | + `reports.export` | `reports.staff.view` new (14) |
| Communication and SMS reports | `reports.view` + `reports.communication.view`; deliveries also `communication.deliveries.view`; SMS also `sms.view`; storage also `storage.view` | + `reports.export` | `reports.communication.view` new (14); the rest reused |
| School activity log (audit) | `audit.view`; finance, inventory and subscription entries also need `finance.reports.view`, `inventory.reports.view`, `subscription.view` | `audit.view` + `audit.export` (not `reports.export`) | `audit.view`, `audit.export` new (14) |
| Platform analytics | `platform.analytics.view`; revenue reports also `platform.billing.view`; SMS usage also `platform.sms.view` | + `platform.analytics.export` | `platform.analytics.view` new (14); **`platform.analytics.export` new (14.1)**; billing and SMS reused |
| Platform activity log (audit) | `platform.activity.view` | + `platform.activity.export` | `platform.activity.view` reused; `platform.activity.export` new (14) |

The workspace overview and trends need only `reports.view`. Each figure on them still checks its own permission.

Some names differ from the examples in the specification so that they fit the existing conventions. Finance and
inventory reports keep their Phase 11 permissions instead of new `reports.finance.view`/`reports.inventory.view`. The
platform audit uses the existing `platform.activity.*` names instead of `platform.audit.*`.

### Phase 14.1: platform analytics export

In Phase 14, a user who could view a platform report could also export it. From Phase 14.1, exporting a platform
analytics report also needs `platform.analytics.export`, which is checked in three places:

1. route middleware on `/platform/analytics/{report}/export`;
2. `AnalyticsController::export` checks it again;
3. the page offers no export formats without it.

The platform activity-log export stays separately authorised by `platform.activity.export`. Neither export
permission grants the other.

## Default holders (system roles)

| Role | Reporting permissions |
|---|---|
| Proprietor, Headteacher | All school permissions (unchanged rule) |
| School Administrator | `reports.view` + student, academic, attendance, staff and communication report views, `reports.export`, `audit.view`. Not `audit.export`, `finance.reports.view`, `inventory.reports.view` or `subscription.view` |
| Assistant Headteacher | `reports.view` + student, academic, attendance and staff report views. No export, no audit |
| Accountant | `reports.view`, `finance.reports.view`, `inventory.reports.view`, `reports.export` |
| Bursar | `reports.view`, `finance.reports.view`. Cannot export; no inventory reports |
| Inventory Officer | `reports.view`, `inventory.reports.view`. Cannot export; no finance reports |
| Examination Officer | `reports.view`, `reports.academics.view` (with its `results.view`/`results.publish`) |
| Admissions Officer | `reports.view`, `reports.students.view` |
| Teacher, Class Teacher, Subject Teacher, Non-teaching Staff, Parent, Student | None |
| Super Admin | Every platform permission, including `platform.analytics.export` |
| SaaS Administrator | `platform.analytics.view`, `platform.billing.view`, `platform.sms.view`, `platform.activity.view`. No analytics export, no activity export |
| Billing Administrator | `platform.analytics.view`, **`platform.analytics.export`**, `platform.billing.view`, `platform.sms.view`. No activity log |
| Sales Administrator | `platform.analytics.view` only (no revenue, no SMS, no export) |
| Support Administrator | None of these |

Billing Administrator is the only role apart from Super Admin with `platform.analytics.export`. It needs to export the
revenue figures that the billing team reconciles. Any other platform user needs a custom grant.

`php artisan access:sync` adds new permissions and gives existing system roles these defaults. It is additive: it
never removes a permission from a role.

## Restrictions that are preserved

| Restriction | How it is kept | Test |
|---|---|---|
| Teacher scope | Academic and attendance reports show only the classes and streams a teacher teaches, unless the role carries `academics.all_classes`. A filter for another class is refused, and a teacher's custom role without `reports.export` cannot export | `ReportPermissionsTest` (academic scope), `ReportWorkspaceTest` |
| Finance / Bursar | The Bursar sees finance reports but cannot export them, and sees no inventory, student or academic reports | `ReportPermissionsTest` (school matrix), `ExportIntegrityTest` |
| Inventory Officer | Inventory reports only; no export; no finance | `ReportPermissionsTest` (school matrix) |
| School Administrator | No finance, inventory or subscription permission it did not already have; no `audit.export` (Phase 10.1/11) | `ReportPermissionsTest` (school matrix) |
| Platform and school separation | `User::hasPermissionTo()` refuses platform permissions in a school context and school permissions on the platform. A school owner gets 403 on platform analytics; a Super Admin who is not a member gets 403 on a school's reports | `ReportPermissionsTest` (tenant-role isolation) |
| Custom roles | Built from the same permissions; nothing is implied. Example: an exporter-only role exports nothing, and a results analyst without `results.view` is refused | `ReportPermissionsTest` (custom roles) |
| Tenant-role isolation | A role held in one school does not apply in another; filters with another school's ids are refused | `ReportPermissionsTest`, `ExportIntegrityTest`, `ReportCalculationsTest` |

## Where permissions are checked (server side)

1. **Route middleware:** `can:reports.view`, `can:reports.export`, `can:audit.view`, `can:audit.export`,
   `can:finance.reports.view`, `can:inventory.reports.view`, `can:platform.analytics.view`,
   `can:platform.analytics.export`, `can:platform.activity.view`, `can:platform.activity.export`.
2. **The report's own permissions:** `ReportCatalogue::allows()` and `PlatformAnalytics::allows()` give 403 when they
   are missing. Unknown reports give 404.
3. **Filter validation:** ids must belong to the current school, and a teacher's classes must be classes they teach
   (422 otherwise). Phase 14.1 added this to the finance (year, term, class, expense category) and inventory
   (category, class, item) report filters, which before quietly matched nothing.
4. **Inside the queries:** `ReportScope` and `TeacherScope`.
5. **Activity log:** `SchoolAuditTrail` leaves out finance, inventory and subscription entries for users without
   those permissions.

The menu only hides links. Every check above runs on the server.
