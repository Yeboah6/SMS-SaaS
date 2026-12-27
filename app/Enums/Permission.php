<?php

namespace App\Enums;

/**
 * The permission catalogue. Add a case only when a module needs it. Platform permissions are evaluated in the
 * platform context and can never be put on a school role.
 */
enum Permission: string
{
    // School: access
    case SchoolDashboardView = 'school.dashboard.view';
    case PortalAccess = 'portal.access';
    // School: students (Phase 9)
    case StudentsView = 'students.view';
    case StudentsCreate = 'students.create';
    case StudentsUpdate = 'students.update';
    case StudentsDelete = 'students.delete';
    case StudentsExport = 'students.export';
    case StudentsAdmit = 'students.admit';
    case StudentsManageEnrolments = 'students.manage_enrolments';
    case StudentsChangeStatus = 'students.change_status';
    case StudentsImport = 'students.import';
    case StudentsManageNotes = 'students.manage_notes';
    case StudentsViewRestrictedNotes = 'students.view_restricted_notes';
    case StudentsManageDocuments = 'students.manage_documents';
    /** Medical and special-support information. */
    case StudentsViewSensitive = 'students.view_sensitive';
    // School: parents and guardians (Phase 9)
    case ParentsView = 'parents.view';
    case ParentsCreate = 'parents.create';
    case ParentsUpdate = 'parents.update';
    case ParentsDelete = 'parents.delete';
    case ParentsManageRelationships = 'parents.manage_relationships';
    // School: teachers and other staff (Phase 9)
    case TeachersView = 'teachers.view';
    case TeachersCreate = 'teachers.create';
    case TeachersUpdate = 'teachers.update';
    case TeachersDelete = 'teachers.delete';
    case TeachersManageIdentity = 'teachers.manage_identity';
    case StaffView = 'staff.view';
    case StaffCreate = 'staff.create';
    case StaffUpdate = 'staff.update';
    case StaffDelete = 'staff.delete';
    case StaffManageDocuments = 'staff.manage_documents';
    // School: classes and subjects (Phase 9)
    case ClassesView = 'classes.view';
    case ClassesCreate = 'classes.create';
    case ClassesUpdate = 'classes.update';
    case ClassesDelete = 'classes.delete';
    case SubjectsView = 'subjects.view';
    case SubjectsCreate = 'subjects.create';
    case SubjectsUpdate = 'subjects.update';
    case SubjectsDelete = 'subjects.delete';
    // School: attendance, finance, examinations, reports
    case AttendanceView = 'attendance.view';
    case AttendanceRecord = 'attendance.record';
    case AttendanceCorrect = 'attendance.correct';
    case FinanceView = 'finance.view';
    case FinanceManage = 'finance.manage';
    case ExaminationsManage = 'examinations.manage';
    case ResultsPublish = 'results.publish';
    case ReportsView = 'reports.view';
    // School: academic management (Phase 10)
    /** Work with the academic records of every class. Without it, a teacher only sees the classes and subjects they teach. */
    case AcademicsAllClasses = 'academics.all_classes';
    case StudentsPromote = 'students.promote';
    case TeachingAssignmentsManage = 'teaching_assignments.manage';
    case StaffAttendanceView = 'staff_attendance.view';
    case StaffAttendanceRecord = 'staff_attendance.record';
    case StaffAttendanceCorrect = 'staff_attendance.correct';
    case ExaminationsView = 'examinations.view';
    case MarksEnter = 'marks.enter';
    case MarksCorrect = 'marks.correct';
    case ResultsView = 'results.view';
    case ReportCardsRemark = 'report_cards.remark';
    case TimetableView = 'timetable.view';
    case TimetableManage = 'timetable.manage';
    case CalendarView = 'calendar.view';
    case CalendarManage = 'calendar.manage';
    // School: administration
    case SchoolSettingsManage = 'school.settings.manage';
    case UsersManage = 'users.manage';
    case RolesManage = 'roles.manage';
    /**
     * Give out the system teaching roles (Teacher, Class Teacher, Subject Teacher) without holding their marks-entry
     * and report-card-remark permissions. See RoleAssignmentPolicy. (Phase 10.1)
     */
    case RolesAssignTeaching = 'roles.assign_teaching';
    // School: own subscription (Phase 6)
    case SubscriptionView = 'subscription.view';
    case SubscriptionManage = 'subscription.manage';
    // Paying the school's own invoices through provider-hosted checkout (Phase 7).
    case SubscriptionPay = 'subscription.pay';
    // School: financial management (Phase 11). finance.view opens the finance dashboard; finance.manage covers the
    // finance settings (payment methods, credit sales, online collection). Neither grants any of the actions below.
    case FinanceFeeCategoriesView = 'finance.fee_categories.view';
    case FinanceFeeCategoriesManage = 'finance.fee_categories.manage';
    case FinanceFeeStructuresView = 'finance.fee_structures.view';
    case FinanceFeeStructuresManage = 'finance.fee_structures.manage';
    case FinanceInvoicesView = 'finance.invoices.view';
    case FinanceInvoicesManage = 'finance.invoices.manage';
    case FinancePaymentsView = 'finance.payments.view';
    case FinancePaymentsRecord = 'finance.payments.record';
    case FinancePaymentsReverse = 'finance.payments.reverse';
    case FinancePaymentsRefund = 'finance.payments.refund';
    case FinanceDiscountsManage = 'finance.discounts.manage';
    case FinanceScholarshipsManage = 'finance.scholarships.manage';
    /** Approve or reject discounts and scholarship awards requested by someone else. */
    case FinanceDiscountsApprove = 'finance.discounts.approve';
    case FinanceExpensesView = 'finance.expenses.view';
    case FinanceExpensesManage = 'finance.expenses.manage';
    case FinanceExpensesApprove = 'finance.expenses.approve';
    case FinanceReportsView = 'finance.reports.view';
    // School: inventory of books and supplies (Phase 11; not a library)
    case InventoryView = 'inventory.view';
    case InventoryManage = 'inventory.manage';
    case InventoryPurchasesManage = 'inventory.purchases.manage';
    case InventoryStockAdjust = 'inventory.stock.adjust';
    case InventorySalesView = 'inventory.sales.view';
    case InventorySalesManage = 'inventory.sales.manage';
    case InventoryReportsView = 'inventory.reports.view';
    // School: communication (Phase 12). Announcements, message templates and the delivery log. SMS sending is Phase 13.
    case AnnouncementsManage = 'announcements.manage';
    case AnnouncementsPublish = 'announcements.publish';
    case CommunicationTemplatesManage = 'communication.templates.manage';
    case CommunicationDeliveriesView = 'communication.deliveries.view';
    // School: SMS and storage (Phase 13). sms.view: balance, allowance, usage and delivery reports (no message text);
    // sms.send: bulk SMS (preview, confirm) and the text of sent messages; storage.view: storage usage.
    // Buying SMS credits, storage or other add-ons uses the existing subscription.manage and subscription.pay.
    case SmsView = 'sms.view';
    case SmsSend = 'sms.send';
    case StorageView = 'storage.view';

    // School: reports, analytics and audit (Phase 14). reports.view opens the Reports and analytics workspace (and the
    // Phase 10 academic reports page); each report category needs its own permission below, while finance and
    // inventory reports keep finance.reports.view and inventory.reports.view. reports.export downloads (CSV, Excel,
    // PDF) a report the user may already open. audit.view: the school's activity log, limited to the areas the user
    // works in; audit.export downloads it.
    case ReportsStudentsView = 'reports.students.view';
    case ReportsAcademicsView = 'reports.academics.view';
    case ReportsAttendanceView = 'reports.attendance.view';
    case ReportsStaffView = 'reports.staff.view';
    case ReportsCommunicationView = 'reports.communication.view';
    case ReportsExport = 'reports.export';
    case AuditView = 'audit.view';
    case AuditExport = 'audit.export';

    // Platform
    case PlatformDashboardView = 'platform.dashboard.view';
    case PlatformSchoolsView = 'platform.schools.view';
    case PlatformSchoolsManage = 'platform.schools.manage';
    case PlatformSubscriptionsView = 'platform.subscriptions.view';
    case PlatformBillingManage = 'platform.billing.manage';
    case PlatformSupportManage = 'platform.support.manage';
    case PlatformSettingsManage = 'platform.settings.manage';
    case PlatformAdminsManage = 'platform.admins.manage';
    case PlatformSchoolsViewDetails = 'platform.schools.view_details';
    case PlatformSchoolsUpdate = 'platform.schools.update';
    case PlatformSchoolsSuspend = 'platform.schools.suspend';
    case PlatformSchoolsReactivate = 'platform.schools.reactivate';
    case PlatformUsersView = 'platform.users.view';
    case PlatformUsersManage = 'platform.users.manage';
    case PlatformRolesView = 'platform.roles.view';
    case PlatformActivityView = 'platform.activity.view';
    case PlatformNotificationsView = 'platform.notifications.view';
    case PlatformSupportView = 'platform.support.view';
    // Platform: subscription engine (Phase 6)
    case PlatformSubscriptionsManage = 'platform.subscriptions.manage';
    case PlatformPlansManage = 'platform.plans.manage';
    // Platform: payments and billing (Phase 7). platform.billing.manage (Phase 5) covers reconciliation and provider settings.
    case PlatformBillingView = 'platform.billing.view';
    case PlatformBillingRefund = 'platform.billing.refund';
    // Platform: SMS (Phase 13). view: usage, wallets and reconciliation; manage: providers and their credentials, the SMS
    // policy, wallet adjustments and reconciliation actions. The add-on catalogue stays with platform.plans.manage.
    case PlatformSmsView = 'platform.sms.view';
    case PlatformSmsManage = 'platform.sms.manage';

    // Platform: analytics and audit (Phase 14). analytics.view: platform-wide aggregates (schools, subscriptions,
    // usage); revenue figures additionally need platform.billing.view. activity.export downloads the platform audit
    // log (platform.activity.view opens it). Neither gives access to a school's own records.
    case PlatformAnalyticsView = 'platform.analytics.view';
    case PlatformActivityExport = 'platform.activity.export';
    // Phase 14.1: downloading platform analytics (CSV, Excel, PDF). Viewing (platform.analytics.view) does not include
    // it; the report's own view permissions (billing for revenue, SMS for SMS usage) are still required as well.
    case PlatformAnalyticsExport = 'platform.analytics.export';

    /**
     * Baseline permissions every member may hold and hand out (they do not make a role "higher" than another).
     */
    public static function isBaseline(string $name): bool
    {
        return $name === self::PortalAccess->value;
    }

    public function isPlatform(): bool
    {
        return str_starts_with($this->value, 'platform.');
    }

    /**
     * @return array<int, self>
     */
    public static function school(): array
    {
        return array_values(array_filter(self::cases(), fn (self $p): bool => ! $p->isPlatform()));
    }

    /**
     * @return array<int, self>
     */
    public static function platform(): array
    {
        return array_values(array_filter(self::cases(), fn (self $p): bool => $p->isPlatform()));
    }

    /**
     * @return array<int, string>
     */
    public static function schoolValues(): array
    {
        return array_map(fn (self $p): string => $p->value, self::school());
    }
}
