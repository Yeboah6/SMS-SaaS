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
            // Everything for people and structure except restricted notes, which stay with the school's leadership. It also
            // holds every teaching permission, because invitations and membership changes refuse a role with permissions
            // the actor lacks: without them an administrator could not invite or manage teachers. Running examinations,
            // correcting submitted marks and publishing results stay with the examination roles.
            self::SchoolAdministrator => [
                $p::SchoolDashboardView, ...$people,
                $p::AttendanceView, $p::AttendanceRecord, $p::AttendanceCorrect,
                $p::FinanceView, $p::ReportsView, $p::SchoolSettingsManage, $p::UsersManage, $p::RolesManage, $p::SubscriptionView,
                $p::AcademicsAllClasses, $p::StudentsPromote, $p::TeachingAssignmentsManage,
                $p::StaffAttendanceView, $p::StaffAttendanceRecord, $p::StaffAttendanceCorrect,
                $p::TimetableManage, $p::CalendarManage, ...$teaching,
            ],
            self::AssistantHeadteacher => [
                $p::SchoolDashboardView, $p::StudentsView, $p::StudentsUpdate, $p::StudentsChangeStatus, $p::StudentsManageNotes,
                $p::StudentsViewRestrictedNotes, $p::StudentsViewSensitive, $p::ParentsView, $p::TeachersView, $p::StaffView,
                $p::ClassesView, $p::SubjectsView, $p::AttendanceView, $p::AttendanceCorrect, $p::ExaminationsManage, $p::ReportsView,
                $p::AcademicsAllClasses, $p::StaffAttendanceView, $p::ExaminationsView, $p::MarksCorrect, $p::ResultsView,
                $p::ReportCardsRemark, $p::TimetableView, $p::CalendarView,
            ],
            self::Accountant => [$p::SchoolDashboardView, $p::StudentsView, $p::ParentsView, $p::ClassesView, $p::FinanceView, $p::FinanceManage, $p::ReportsView, $p::SubscriptionView, $p::SubscriptionPay, $p::CalendarView],
            self::Bursar => [$p::SchoolDashboardView, $p::FinanceView, $p::FinanceManage, $p::ReportsView, $p::SubscriptionView, $p::SubscriptionPay, $p::CalendarView],
            self::Teacher, self::ClassTeacher => [$p::PortalAccess, $p::StudentsView, $p::StudentsManageNotes, $p::ClassesView, $p::SubjectsView, $p::AttendanceView, $p::AttendanceRecord, ...$teaching],
            self::SubjectTeacher => [$p::PortalAccess, $p::StudentsView, $p::ClassesView, $p::SubjectsView, $p::AttendanceView, ...$teaching],
            self::ExaminationOfficer => [
                $p::SchoolDashboardView, $p::StudentsView, $p::ClassesView, $p::SubjectsView, $p::ExaminationsManage, $p::ResultsPublish, $p::ReportsView,
                $p::AcademicsAllClasses, $p::ExaminationsView, $p::MarksEnter, $p::MarksCorrect, $p::ResultsView, $p::TimetableView, $p::CalendarView,
            ],
            self::AdmissionsOfficer => [
                $p::SchoolDashboardView, $p::StudentsView, $p::StudentsCreate, $p::StudentsUpdate, $p::StudentsAdmit,
                $p::StudentsManageEnrolments, $p::StudentsImport, $p::StudentsManageDocuments, $p::ParentsView, $p::ParentsCreate,
                $p::ParentsUpdate, $p::ParentsManageRelationships, $p::ClassesView, $p::SubjectsView, $p::CalendarView,
            ],
            self::InventoryOfficer => [$p::SchoolDashboardView, $p::CalendarView],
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
