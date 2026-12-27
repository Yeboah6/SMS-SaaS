<?php

namespace App\Enums;

/** System-defined school roles. Each school gets its own copy; schools may add custom roles next to them. */
enum SchoolRole: string
{
    case Proprietor = 'Proprietor';
    case Headteacher = 'Headteacher';
    case SchoolAdministrator = 'School Administrator';
    case AssistantHeadteacher = 'Assistant Headteacher';
    case Accountant = 'Accountant';
    case Bursar = 'Bursar';
    case Teacher = 'Teacher';
    case ClassTeacher = 'Class Teacher';
    case SubjectTeacher = 'Subject Teacher';
    case ExaminationOfficer = 'Examination Officer';
    case AdmissionsOfficer = 'Admissions Officer';
    case InventoryOfficer = 'Inventory Officer';
    case NonTeachingStaff = 'Non-teaching Staff';
    case Parent = 'Parent';
    case Student = 'Student';

    /**
     * Initial permission mapping applied when a school's roles are first created.
     *
     * @return array<int, Permission>
     */
    public function permissions(): array
    {
        $p = Permission::class;

        // Phase 9 people and structure permissions, grouped for the defaults below.
        $people = [
            $p::StudentsView, $p::StudentsCreate, $p::StudentsUpdate, $p::StudentsDelete, $p::StudentsExport, $p::StudentsAdmit,
            $p::StudentsManageEnrolments, $p::StudentsChangeStatus, $p::StudentsImport, $p::StudentsManageNotes,
            $p::StudentsManageDocuments, $p::StudentsViewSensitive,
            $p::ParentsView, $p::ParentsCreate, $p::ParentsUpdate, $p::ParentsDelete, $p::ParentsManageRelationships,
            $p::TeachersView, $p::TeachersCreate, $p::TeachersUpdate, $p::TeachersDelete, $p::TeachersManageIdentity,
            $p::StaffView, $p::StaffCreate, $p::StaffUpdate, $p::StaffDelete, $p::StaffManageDocuments,
            $p::ClassesView, $p::ClassesCreate, $p::ClassesUpdate, $p::ClassesDelete,
            $p::SubjectsView, $p::SubjectsCreate, $p::SubjectsUpdate, $p::SubjectsDelete,
        ];

        // Phase 10: what every teacher needs for their own classes and subjects (narrowed by academics.all_classes).
        $teaching = [$p::ExaminationsView, $p::MarksEnter, $p::ResultsView, $p::ReportCardsRemark, $p::TimetableView, $p::CalendarView];

        return match ($this) {
            self::Proprietor, self::Headteacher => Permission::school(),
            // Everything for people and structure except restricted notes, which stay with the school's leadership. Staff
            // administration, not academic work: no marks entry, report card remarks or examination permissions. It
            // can still invite and manage teachers through roles.assign_teaching (see RoleAssignmentPolicy).
            self::SchoolAdministrator => [
                $p::SchoolDashboardView, ...$people,
                $p::AttendanceView, $p::AttendanceRecord, $p::AttendanceCorrect,
                $p::FinanceView, $p::ReportsView, $p::SchoolSettingsManage, $p::UsersManage, $p::RolesManage, $p::RolesAssignTeaching,
                $p::SubscriptionView,
                $p::AcademicsAllClasses, $p::StudentsPromote, $p::TeachingAssignmentsManage,
                $p::StaffAttendanceView, $p::StaffAttendanceRecord, $p::StaffAttendanceCorrect,
                $p::ExaminationsView, $p::ResultsView, $p::TimetableView, $p::TimetableManage, $p::CalendarView, $p::CalendarManage,
                // Phase 12: school communication (announcements, message wording, delivery log).
                $p::AnnouncementsManage, $p::AnnouncementsPublish, $p::CommunicationTemplatesManage, $p::CommunicationDeliveriesView,
                // Phase 13: SMS (balance, delivery reports, bulk sends) and storage usage. Buying credits is not included.
                $p::SmsView, $p::SmsSend, $p::StorageView,
                // Phase 14: reports on the records it manages, and the activity log (finance and inventory entries stay
                // hidden from it, like the finance and inventory reports, which it does not get).
                $p::ReportsStudentsView, $p::ReportsAcademicsView, $p::ReportsAttendanceView, $p::ReportsStaffView,
                $p::ReportsCommunicationView, $p::ReportsExport, $p::AuditView,
            ],
            self::AssistantHeadteacher => [
                $p::SchoolDashboardView, $p::StudentsView, $p::StudentsUpdate, $p::StudentsChangeStatus, $p::StudentsManageNotes,
                $p::StudentsViewRestrictedNotes, $p::StudentsViewSensitive, $p::ParentsView, $p::TeachersView, $p::StaffView,
                $p::ClassesView, $p::SubjectsView, $p::AttendanceView, $p::AttendanceCorrect, $p::ExaminationsManage, $p::ReportsView,
                $p::AcademicsAllClasses, $p::StaffAttendanceView, $p::ExaminationsView, $p::MarksCorrect, $p::ResultsView,
                $p::ReportCardsRemark, $p::TimetableView, $p::CalendarView,
                // Phase 12: academic leadership writes and publishes announcements.
                $p::AnnouncementsManage, $p::AnnouncementsPublish,
                // Phase 14: student, academic, attendance and staff reports (no export).
                $p::ReportsStudentsView, $p::ReportsAcademicsView, $p::ReportsAttendanceView, $p::ReportsStaffView,
            ],
            // Phase 11: the finance work of the school, except approving discounts, scholarship awards and expenses,
            // which stays with the Proprietor and Headteacher (someone other than the person who asked for them).
            self::Accountant => [
                $p::SchoolDashboardView, $p::StudentsView, $p::ParentsView, $p::ClassesView, $p::FinanceView, $p::FinanceManage, $p::ReportsView,
                $p::SubscriptionView, $p::SubscriptionPay, $p::CalendarView,
                $p::FinanceFeeCategoriesView, $p::FinanceFeeCategoriesManage, $p::FinanceFeeStructuresView, $p::FinanceFeeStructuresManage,
                $p::FinanceInvoicesView, $p::FinanceInvoicesManage, $p::FinancePaymentsView, $p::FinancePaymentsRecord,
                $p::FinancePaymentsReverse, $p::FinancePaymentsRefund, $p::FinanceDiscountsManage, $p::FinanceScholarshipsManage,
                $p::FinanceExpensesView, $p::FinanceExpensesManage, $p::FinanceReportsView,
                $p::InventoryView, $p::InventorySalesView, $p::InventoryReportsView,
                // Phase 14: download the finance and inventory reports it already sees.
                $p::ReportsExport,
            ],
            // Phase 11: day-to-day collection: invoices, payments at the counter, expenses and book sales. No reversals,
            // refunds, fee set-up or discounts.
            self::Bursar => [
                $p::SchoolDashboardView, $p::FinanceView, $p::FinanceManage, $p::ReportsView, $p::SubscriptionView, $p::SubscriptionPay, $p::CalendarView,
                $p::FinanceFeeCategoriesView, $p::FinanceFeeStructuresView, $p::FinanceInvoicesView, $p::FinanceInvoicesManage,
                $p::FinancePaymentsView, $p::FinancePaymentsRecord, $p::FinanceExpensesView, $p::FinanceExpensesManage, $p::FinanceReportsView,
                $p::InventoryView, $p::InventorySalesView, $p::InventorySalesManage,
            ],
            self::Teacher, self::ClassTeacher => [$p::PortalAccess, $p::StudentsView, $p::StudentsManageNotes, $p::ClassesView, $p::SubjectsView, $p::AttendanceView, $p::AttendanceRecord, ...$teaching],
            self::SubjectTeacher => [$p::PortalAccess, $p::StudentsView, $p::ClassesView, $p::SubjectsView, $p::AttendanceView, ...$teaching],
            self::ExaminationOfficer => [
                $p::SchoolDashboardView, $p::StudentsView, $p::ClassesView, $p::SubjectsView, $p::ExaminationsManage, $p::ResultsPublish, $p::ReportsView,
                $p::AcademicsAllClasses, $p::ExaminationsView, $p::MarksEnter, $p::MarksCorrect, $p::ResultsView, $p::TimetableView, $p::CalendarView,
                // Phase 14: examination and result analytics.
                $p::ReportsAcademicsView,
            ],
            self::AdmissionsOfficer => [
                $p::SchoolDashboardView, $p::StudentsView, $p::StudentsCreate, $p::StudentsUpdate, $p::StudentsAdmit,
                $p::StudentsManageEnrolments, $p::StudentsImport, $p::StudentsManageDocuments, $p::ParentsView, $p::ParentsCreate,
                $p::ParentsUpdate, $p::ParentsManageRelationships, $p::ClassesView, $p::SubjectsView, $p::CalendarView,
                // Phase 14: admission, enrolment and guardian statistics.
                $p::ReportsView, $p::ReportsStudentsView,
            ],
            // Phase 11: the store. Selling records the payment through the sale itself, not finance.payments.record.
            self::InventoryOfficer => [
                $p::SchoolDashboardView, $p::CalendarView,
                $p::InventoryView, $p::InventoryManage, $p::InventoryPurchasesManage, $p::InventoryStockAdjust,
                $p::InventorySalesView, $p::InventorySalesManage, $p::InventoryReportsView,
                // Phase 14: the Reports workspace, where it sees the inventory reports only.
                $p::ReportsView,
            ],
            self::NonTeachingStaff, self::Parent, self::Student => [$p::PortalAccess],
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $r): string => $r->value, self::cases());
    }
}
