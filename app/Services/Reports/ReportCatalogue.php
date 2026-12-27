<?php

namespace App\Services\Reports;

use App\Enums\Communication\CommunicationChannel;
use App\Enums\Communication\DeliveryStatus;
use App\Enums\Communication\MessageCategory;
use App\Enums\People\StaffCategory;
use App\Enums\People\StudentStatus;
use App\Enums\Permission;
use App\Enums\Subscriptions\SmsTransactionType;
use App\Models\User;
use App\Services\Finance\FinanceReports;
use App\Services\Inventory\InventoryReports;

/**
 * Phase 14. The school reporting workspace: every report, the category it belongs to, the permissions it needs, the
 * filters it understands and the service that computes it. Finance, inventory and the Phase 10 academic reports keep
 * their own pages and are listed here as links, so there is one directory and no second implementation.
 *
 * A report needs reports.view (the workspace) plus every permission in "permissions", and at least one of "any" when
 * given. The same rules decide the directory, opening a report and exporting it (which also needs reports.export).
 */
class ReportCatalogue
{
    public const CATEGORIES = [
        'management' => ['Overview', 'Key figures and year-on-year trends across the areas you can see.'],
        'students' => ['Students', 'Population, enrolment, admissions, leavers, capacity and guardians.'],
        'academics' => ['Academics', 'Published examination results: subjects, classes, grades, top students and support.'],
        'attendance' => ['Attendance', 'Student and staff attendance by day, week, month, term, class and student.'],
        'finance' => ['Finance', 'School fees, collections, outstanding balances, refunds and expenses.'],
        'inventory' => ['Inventory', 'Stock, valuation, purchases, sales and write-offs.'],
        'staff' => ['Staff', 'Staff numbers, departments, subject allocation, accounts and activity.'],
        'communication' => ['Communication', 'Announcements, notification delivery, SMS credits and storage.'],
    ];

    public function __construct(
        private readonly StudentReports $students,
        private readonly AcademicPerformanceReports $academics,
        private readonly AttendanceReports $attendance,
        private readonly StaffReports $staff,
        private readonly CommunicationReports $communication,
        private readonly ManagementOverview $overview,
    ) {}

    /**
     * Every report of the workspace (not the linked pages).
     *
     * @return array<string, array<string, mixed>>
     */
    public function reports(): array
    {
        $students = [Permission::ReportsStudentsView];
        $academics = [Permission::ReportsAcademicsView];
        $results = [Permission::ResultsView, Permission::ResultsPublish];
        $attendance = [Permission::ReportsAttendanceView, Permission::AttendanceView];
        $sms = [Permission::ReportsCommunicationView, Permission::SmsView];
        $deliveries = [Permission::ReportsCommunicationView, Permission::CommunicationDeliveriesView];
        $period = ['year', 'term', 'from', 'to'];
        $s = $this->students;
        $a = $this->academics;
        $t = $this->attendance;
        $f = $this->staff;
        $c = $this->communication;

        $reports = [
            // H. Management
            'overview' => ['management', 'School overview', 'Key figures of today and this term, one line per area you can see.', [], [], [],
                fn ($scope) => $this->overview->overview($scope)],
            'trends' => ['management', 'Year-on-year trends', 'Enrolments, attendance and fees for each academic year.', [], [], [],
                fn ($scope) => $this->overview->trends($scope)],

            // A. Students
            'students-population' => ['students', 'Student population', 'Every student record by status (active, withdrawn, graduated …) and gender.', $students, [], [],
                fn ($scope) => $s->population($scope)],
            'students-by-class' => ['students', 'Students by class and stream', 'Active enrolments of a year by class and stream, with gender and class capacity.', $students, [], ['year', 'class', 'stream'],
                fn ($scope, $x) => $s->byClass($scope, $x)],
            'students-by-term' => ['students', 'Enrolment by term', 'For each term: enrolled at the start and end, joined and left.', $students, [], ['yearOnly'],
                fn ($scope, $x) => $s->byTerm($scope, $x)],
            'students-admissions' => ['students', 'Admissions', 'Students admitted each month, by admission source.', $students, [], $period,
                fn ($scope, $x) => $s->admissions($scope, $x)],
            'students-enrolment-history' => ['students', 'Enrolment history and re-enrolment', 'Enrolments of every academic year: new students, re-enrolments and how enrolments ended.', $students, [], [],
                fn ($scope) => $s->enrolmentHistory($scope)],
            'students-leavers' => ['students', 'Transfers, withdrawals and graduations', 'Students who left in a period, with their last class.', $students, [], [...$period, 'status'],
                fn ($scope, $x, $page) => $s->leavers($scope, $x, $page), true, ['status' => $this->options([StudentStatus::Transferred, StudentStatus::Withdrawn, StudentStatus::Graduated])]],
            'students-capacity' => ['students', 'Capacity utilisation', 'Active students against the subscription capacity and each class capacity.', $students, [], [],
                fn ($scope) => $s->capacity($scope)],
            'students-guardians' => ['students', 'Guardian statistics', 'Guardians by relationship, portal accounts, and students with or without a guardian.', $students, [], [],
                fn ($scope) => $s->guardians($scope)],

            // B. Academics (published results only)
            'academics-exam-summary' => ['academics', 'Examination summary', 'Each published examination: students, mean, pass rate, publication and report cards.', $academics, $results, ['year', 'term'],
                fn ($scope, $x) => $a->examinationSummary($scope, $x)],
            'academics-subjects' => ['academics', 'Subject performance', 'Mean, highest, lowest and pass rate of each subject in one examination.', $academics, $results, ['examination', 'class', 'stream'],
                fn ($scope, $x) => $a->subjectPerformance($scope, $x)],
            'academics-classes' => ['academics', 'Class and stream performance', 'Results of each class and stream in one examination.', $academics, $results, ['examination', 'class'],
                fn ($scope, $x) => $a->classPerformance($scope, $x)],
            'academics-grades' => ['academics', 'Grade distribution', 'How many results fall in each grade of the school\'s grading system.', $academics, $results, ['examination', 'class', 'stream', 'subject'],
                fn ($scope, $x) => $a->gradeDistribution($scope, $x)],
            'academics-top-students' => ['academics', 'Top students', 'Highest means of an examination, only when every result is complete.', $academics, $results, ['examination', 'class', 'stream'],
                fn ($scope, $x) => $a->topStudents($scope, $x)],
            'academics-support' => ['academics', 'Students needing support', 'Students who failed several subjects in an examination.', $academics, $results, ['examination', 'class', 'stream'],
                fn ($scope, $x, $page) => $a->supportNeeded($scope, $x, $page), true],
            'academics-participation' => ['academics', 'Participation and absence', 'Results, absences and exemptions per subject of an examination.', $academics, $results, ['examination', 'class', 'stream'],
                fn ($scope, $x) => $a->participation($scope, $x)],
            'academics-publication' => ['academics', 'Publication status', 'Which examinations and report cards are published, and which are not.', $academics, $results, ['year', 'term'],
                fn ($scope, $x) => $a->publication($scope, $x)],
            'academics-term-comparison' => ['academics', 'Term comparison', 'Mean score and pass rate of each term with published results.', $academics, $results, [],
                fn ($scope) => $a->termComparison($scope)],

            // C. Attendance
            'attendance-by-period' => ['attendance', 'Attendance by day, week or month', 'Registers taken and marks recorded over a period, grouped by day, week or month.', $attendance, [], ['term', 'from', 'to', 'group', 'class', 'stream'],
                fn ($scope, $x) => $t->byPeriod($scope, $x), false, ['group' => [['value' => 'day', 'label' => 'By day'], ['value' => 'week', 'label' => 'By week'], ['value' => 'month', 'label' => 'By month']]]],
            'attendance-by-class' => ['attendance', 'Attendance by class', 'Each class and stream register: marks and attendance rate.', $attendance, [], ['term', 'from', 'to'],
                fn ($scope, $x) => $t->byClass($scope, $x)],
            'attendance-by-student' => ['attendance', 'Attendance by student', 'Every student of a class with their marks and attendance rate.', $attendance, [], ['term', 'from', 'to', 'class', 'stream'],
                fn ($scope, $x, $page) => $t->byStudent($scope, $x, $page), true],
            'attendance-frequent-absence' => ['attendance', 'Frequent absences', 'Students whose attendance rate is below the threshold.', $attendance, [], ['term', 'from', 'to', 'class', 'stream'],
                fn ($scope, $x, $page) => $t->frequentAbsences($scope, $x, $page), true],
            'attendance-term-comparison' => ['attendance', 'Attendance term comparison', 'Student (and staff) attendance rate of each term.', $attendance, [], [],
                fn ($scope) => $t->termComparison($scope)],
            'attendance-staff' => ['attendance', 'Staff attendance', 'Each staff member\'s attendance marks and rate.', [Permission::ReportsAttendanceView, Permission::StaffAttendanceView], [], ['term', 'from', 'to'],
                fn ($scope, $x) => $t->staff($scope, $x)],

            // F. Staff
            'staff-population' => ['staff', 'Staff population', 'Staff by employment status, teaching and non-teaching, and gender.', [Permission::ReportsStaffView], [], [],
                fn () => $f->population()],
            'staff-departments' => ['staff', 'Departments and job titles', 'Employed staff by department or job title.', [Permission::ReportsStaffView], [], ['group'],
                fn ($scope, $x) => $f->departments($x), false, ['group' => [['value' => 'department', 'label' => 'By department'], ['value' => 'job_title', 'label' => 'By job title']]]],
            'staff-allocation' => ['staff', 'Subject allocation', 'Each subject of each class with its teachers, and those without one.', [Permission::ReportsStaffView], [], ['class', 'status'],
                fn ($scope, $x, $page) => $f->allocation($x, $page), true, ['status' => [['value' => 'unallocated', 'label' => 'Not allocated only']]]],
            'staff-accounts' => ['staff', 'Staff accounts', 'Whether each staff member has a school account, an invitation or none.', [Permission::ReportsStaffView], [], ['category', 'status'],
                fn ($scope, $x, $page) => $f->accounts($x, $page), true, [
                    'category' => $this->options(StaffCategory::cases()),
                    'status' => collect(StaffReports::accountStates())->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
                ]],
            'staff-activity' => ['staff', 'Staff activity', 'Sign-ins and recorded actions of each staff member, from the activity log.', [Permission::ReportsStaffView, Permission::AuditView], [], $period,
                fn ($scope, $x, $page) => $f->activity($x, $page), true],
            'staff-attendance' => ['staff', 'Staff attendance', 'Each staff member\'s attendance marks and rate.', [Permission::ReportsStaffView, Permission::StaffAttendanceView], [], ['term', 'from', 'to'],
                fn ($scope, $x) => $t->staff($scope, $x)],

            // G. Communication, SMS and storage
            'communication-announcements' => ['communication', 'Announcements', 'Announcements published, their audience and how many have read them.', [Permission::ReportsCommunicationView], [], $period,
                fn ($scope, $x, $page) => $c->announcements($x, $page), true],
            'communication-deliveries' => ['communication', 'Notification delivery', 'In-app, e-mail and SMS notifications by status, with failure rates.', $deliveries, [], [...$period, 'channel'],
                fn ($scope, $x) => $c->deliveries($x), false, ['channel' => $this->options(CommunicationChannel::cases())]],
            'communication-delivery-log' => ['communication', 'Delivery log', 'Each notification sent or attempted (no message content).', $deliveries, [], [...$period, 'channel', 'status'],
                fn ($scope, $x, $page) => $c->deliveryLog($x, $page), true, ['channel' => $this->options(CommunicationChannel::cases()), 'status' => $this->options(DeliveryStatus::cases())]],
            'sms-usage' => ['communication', 'SMS usage by term', 'Included allowance received, used and expired, and purchased credits bought and used, per term.', $sms, [], [],
                fn () => $c->smsUsage()],
            'sms-wallet' => ['communication', 'SMS wallet', 'Credits received, bought, used, returned, expired and adjusted, and what is left of each kind.', $sms, [], [],
                fn () => $c->smsWallet()],
            'sms-ledger' => ['communication', 'SMS ledger: top-ups, use and expiry', 'Every wallet entry, optionally of one type (top-ups, expiry, use …).', $sms, [], [...$period, 'type'],
                fn ($scope, $x, $page) => $c->smsLedger($x, $page), true, ['type' => $this->options(SmsTransactionType::cases())]],
            'sms-delivery' => ['communication', 'SMS delivery status', 'Messages accepted by the provider, delivery confirmed, failed and pending.', $sms, [], [...$period, 'category'],
                fn ($scope, $x) => $c->smsDelivery($x), false, ['category' => $this->options(MessageCategory::cases())]],
            'sms-failures' => ['communication', 'Failed and undelivered SMS', 'Messages that failed or were reported undelivered, with credits returned.', $sms, [], [...$period, 'category'],
                fn ($scope, $x, $page) => $c->smsFailures($x, $page), true, ['category' => $this->options(MessageCategory::cases())]],
            'sms-trend' => ['communication', 'SMS trend', 'Messages and credits used each month.', $sms, [], [...$period, 'category'],
                fn ($scope, $x) => $c->smsTrend($x), false, ['category' => $this->options(MessageCategory::cases())]],
            'storage' => ['communication', 'Storage usage', 'Storage used by category against the plan storage and storage add-ons.', [Permission::ReportsCommunicationView, Permission::StorageView], [], [],
                fn () => $c->storage()],
        ];

        return collect($reports)->map(fn (array $r, string $key) => [
            'key' => $key, 'category' => $r[0], 'title' => $r[1], 'description' => $r[2], 'permissions' => $r[3], 'any' => $r[4],
            'controls' => $r[5], 'run' => $r[6], 'paged' => $r[7] ?? false, 'choices' => $r[8] ?? [],
        ])->all();
    }

    /**
     * Reports with their own pages (Phase 10 and 11), listed in the directory.
     *
     * @return array<int, array<string, mixed>>
     */
    public function links(): array
    {
        $links = [
            ['academics', 'Individual student history', 'Open a student\'s profile for their attendance, results, report cards and enrolment history.', '/school/students', [Permission::StudentsView]],
            ['academics', 'Results by class and subject (Phase 10)', 'The academic reports page: performance of a published examination by class and subject.', '/school/academic-reports?report=performance', [], [Permission::ResultsView, Permission::ResultsPublish]],
            ['academics', 'Promotions, repetitions and graduations', 'Promotion decisions of an academic year.', '/school/academic-reports?report=promotions', [Permission::StudentsPromote]],
            ['staff', 'Teaching load', 'Open assignments and timetabled lessons of each teacher.', '/school/academic-reports?report=teaching-load', [Permission::TeachersView]],
            ['staff', 'Timetable coverage', 'Lessons scheduled for each class this term.', '/school/academic-reports?report=timetable', [Permission::TimetableView]],
        ];

        foreach (FinanceReports::TYPES as $key => [$title, $description]) {
            $links[] = ['finance', $title, $description, "/school/finance/reports/{$key}", [Permission::FinanceReportsView]];
        }

        foreach (InventoryReports::TYPES as $key => [$title, $description]) {
            $links[] = ['inventory', $title, $description, "/school/inventory/reports/{$key}", [Permission::InventoryReportsView]];
        }

        return array_map(fn (array $l) => [
            'key' => null, 'category' => $l[0], 'title' => $l[1], 'description' => $l[2], 'href' => $l[3], 'permissions' => $l[4], 'any' => $l[5] ?? [],
        ], $links);
    }

    /** @return array<string, mixed>|null */
    public function find(string $key): ?array
    {
        return $this->reports()[$key] ?? null;
    }

    /** Whether the user may open a report or a linked page (reports.view is checked by the route). */
    public function allows(User $user, array $report): bool
    {
        $has = fn (Permission $p) => $user->hasPermissionTo($p->value);

        return collect($report['permissions'])->every($has) && ($report['any'] === [] || collect($report['any'])->contains($has));
    }

    /**
     * The directory: categories with the reports and pages the user may open, each with its link.
     *
     * @return array<int, array<string, mixed>>
     */
    public function directory(User $user): array
    {
        $entries = collect([...array_values($this->reports()), ...$this->links()])
            ->filter(fn (array $r) => $this->allows($user, $r))
            ->map(fn (array $r) => [
                'key' => $r['key'], 'category' => $r['category'], 'title' => $r['title'], 'description' => $r['description'],
                'href' => $r['href'] ?? "/school/reports/{$r['key']}", 'exportable' => $r['key'] !== null,
            ])->groupBy('category');

        return collect(self::CATEGORIES)->map(fn (array $c, string $key) => [
            'key' => $key, 'title' => $c[0], 'description' => $c[1], 'reports' => ($entries[$key] ?? collect())->values()->all(),
        ])->filter(fn (array $c) => $c['reports'] !== [])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $filters  validated
     * @param  array{page: int, perPage: int}|null  $page  null for an export (every row up to the export limit)
     * @return array<string, mixed>
     */
    public function run(array $report, ReportScope $scope, array $filters, ?array $page): array
    {
        $result = ($report['run'])($scope, $filters, $report['paged'] ? $page : null);
        $result['scope'] ??= ['Whole school'];

        return $result;
    }

    /**
     * @param  array<int, \UnitEnum>  $cases
     * @return array<int, array{value: string, label: string}>
     */
    private function options(array $cases): array
    {
        return array_map(fn ($c) => ['value' => $c->value, 'label' => method_exists($c, 'label') ? $c->label() : ucfirst((string) $c->value)], $cases);
    }
}
