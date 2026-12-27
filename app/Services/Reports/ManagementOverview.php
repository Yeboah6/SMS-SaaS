<?php

namespace App\Services\Reports;

use App\Enums\Academic\AttendanceStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Services\Finance\FinanceReports;
use App\Services\Finance\FinanceSettings;
use App\Services\Inventory\InventoryReports;
use App\Services\Reports\Concerns\BuildsReports;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Subscriptions\CapacityService;
use App\Services\Subscriptions\SmsWalletService;
use App\Services\Tenancy\SchoolContext;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Phase 14 management summaries. Every figure comes from the report or service that owns it (no second calculation),
 * and each line is only included when the user holds the permissions of the report it comes from, so the overview
 * never shows more than the user's own reports would.
 */
class ManagementOverview
{
    use BuildsReports;

    public function __construct(
        private readonly StudentReports $students,
        private readonly StaffReports $staff,
        private readonly AttendanceReports $attendance,
        private readonly AcademicPerformanceReports $academics,
        private readonly FinanceReports $finance,
        private readonly FinanceSettings $financeSettings,
        private readonly InventoryReports $inventory,
        private readonly SmsWalletService $wallet,
        private readonly SchoolStorageUsage $storage,
        private readonly CapacityService $capacity,
        private readonly SchoolContext $context,
    ) {}

    /** Key figures of the school today and this term, one line per figure the user may see. */
    public function overview(ReportScope $scope): array
    {
        $user = $scope->user();
        $can = fn (Permission ...$p) => collect($p)->every(fn (Permission $x) => $user->hasPermissionTo($x->value));
        $term = AcademicTerm::query()->active()->with('academicYear:id,name')->first();
        $termName = $term ? trim($term->name.' · '.$term->academicYear?->name) : null;
        $rows = [];
        $line = function (string $area, string $measure, string $value, ?string $note = null, ?string $report = null) use (&$rows): void {
            $rows[] = compact('area', 'measure', 'value', 'note') + ['link' => $report === null ? null : match (true) {
                str_starts_with($report, 'finance:') => '/school/finance/reports/'.substr($report, 8),
                str_starts_with($report, 'inventory:') => '/school/inventory/reports/'.substr($report, 10),
                default => "/school/reports/{$report}",
            }];
        };

        if ($can(Permission::ReportsStudentsView)) {
            $population = collect($this->students->population($scope)['summary']);
            $line('Students', 'Active students', (string) $population->firstWhere('label', 'Active students')['value'], $scope->label(true), 'students-population');

            if ($scope->studentsSchoolWide()) {
                $cap = $this->capacity->summary($this->context->schoolOrFail());
                $line('Students', 'Student capacity used', $cap['permitted'] !== null && $cap['active'] !== null ? $cap['active'].' of '.$cap['permitted'] : 'Not set', 'Subscription capacity (active students)', 'students-capacity');
            }
        }

        if ($can(Permission::ReportsStaffView)) {
            $staff = collect($this->staff->population()['summary']);
            $line('Staff', 'Staff employed', (string) $staff->first()['value'], 'Teaching '.$staff->get(1)['value'].' · non-teaching '.$staff->get(2)['value'], 'staff-population');
        }

        if ($can(Permission::ReportsAttendanceView, Permission::AttendanceView) && $term !== null) {
            $rate = $this->attendance->byClass($scope, ['term' => $term->getKey()])['totals']['rate'] ?? null;
            $line('Attendance', 'Student attendance this term', $rate === null ? 'No registers yet' : $rate.' %', $termName, 'attendance-by-class');
        }

        if ($can(Permission::ReportsAcademicsView) && ($user->hasPermissionTo(Permission::ResultsView->value) || $user->hasPermissionTo(Permission::ResultsPublish->value))) {
            $latest = $this->academics->examinationSummary($scope, [])['rows'][0] ?? null;
            $line('Academics', 'Latest published examination', $latest ? $latest['examination'].' ('.$latest['term'].')' : 'None published yet', null, 'academics-exam-summary');

            if ($latest) {
                $line('Academics', 'Mean score · pass rate', ($latest['mean'] ?? '—').' · '.($latest['passRate'] === null ? '—' : $latest['passRate'].' %'), 'Published results only', 'academics-exam-summary');
            }
        }

        if ($can(Permission::FinanceReportsView) && $term !== null) {
            $currency = $this->financeSettings->currency();
            $invoices = $this->finance->invoices(['term' => $term->getKey()])->get(['total', 'amount_paid']);
            $billed = $invoices->reduce(fn (Money $t, $i) => $t->plus(Money::of((string) $i->total, $currency)), Money::zero($currency));
            $paid = $invoices->reduce(fn (Money $t, $i) => $t->plus(Money::of((string) $i->amount_paid, $currency)), Money::zero($currency));
            $line('Finance', 'Fees billed this term', (string) $billed, $termName, 'finance:termly-collection');
            $line('Finance', 'Collected on this term\'s invoices', (string) $paid, $this->rate((float) $paid->amount(), (float) $billed->amount()) === null ? null : $this->rate((float) $paid->amount(), (float) $billed->amount()).' % of billed', 'finance:fee-collection');
            $line('Finance', 'Money received this term', (string) $this->finance->collected($term->start_date->toDateString(), $term->end_date->toDateString()), 'Payments less completed refunds', 'finance:collection-trend');
        }

        if ($can(Permission::InventoryReportsView)) {
            $value = $this->inventory->run('valuation', [])['totals']['value'] ?? '0.00';
            $line('Inventory', 'Stock value', (string) Money::of((string) $value, $this->financeSettings->currency()), 'At weighted average cost', 'inventory:valuation');
            $line('Inventory', 'Items low or out of stock', count($this->inventory->run('low-stock', [])['rows']).' low · '.count($this->inventory->run('out-of-stock', [])['rows']).' out', null, 'inventory:low-stock');
        }

        if ($can(Permission::ReportsCommunicationView, Permission::SmsView)) {
            $b = $this->wallet->breakdown($this->context->schoolOrFail());
            $line('Communication', 'SMS credits', (string) $b['balance'], $b['includedRemaining'].' included (expire at term end) · '.$b['purchasedRemaining'].' purchased', 'sms-wallet');
        }

        if ($can(Permission::ReportsCommunicationView, Permission::StorageView)) {
            $s = $this->storage->summary($this->context->schoolOrFail());
            $line('Communication', 'Storage used', round($s['usedBytes'] / 1048576, 1).' MB', $s['configured'] ? 'of '.round($s['quotaBytes'] / 1048576).' MB' : 'Storage not configured (never unlimited)', 'storage');
        }

        return [
            'columns' => [$this->col('area', 'Area'), $this->col('measure', 'Measure'), $this->col('value', 'Value'), $this->col('note', 'Details')],
            'rows' => $rows,
            'period' => $this->period($term?->start_date->toDateString(), $term?->end_date->toDateString(), $termName ? 'Today and '.$termName : 'Today'),
            'scope' => [$scope->label(true)],
            'notes' => ['Only the figures your permissions allow are shown. Open a line for the full report.'],
        ];
    }

    /** Per academic year: enrolments and new students, attendance and (with finance reports) fees billed and received. */
    public function trends(ReportScope $scope): array
    {
        $user = $scope->user();
        $years = AcademicYear::query()->orderBy('start_date')->get(['id', 'name', 'start_date', 'end_date']);
        $enrolments = $user->hasPermissionTo(Permission::ReportsStudentsView->value)
            ? collect($this->students->enrolmentHistory($scope)['rows'])->keyBy('year') : null;
        $attendance = $user->hasPermissionTo(Permission::ReportsAttendanceView->value) && $user->hasPermissionTo(Permission::AttendanceView->value)
            ? $this->attendanceByYear($scope) : null;
        $finance = $user->hasPermissionTo(Permission::FinanceReportsView->value)
            ? collect($this->finance->run('annual-collection', [])['rows'])->keyBy('period') : null;

        $rows = $years->map(function (AcademicYear $y) use ($enrolments, $attendance, $finance) {
            $row = ['year' => $y->name];

            if ($enrolments !== null) {
                $row['enrolments'] = (int) ($enrolments[$y->name]['total'] ?? 0);
                $row['new'] = (int) ($enrolments[$y->name]['new'] ?? 0);
            }

            if ($attendance !== null) {
                $row['attendance'] = $attendance[$y->id] ?? null;
            }

            if ($finance !== null) {
                $row['billed'] = $finance[$y->name]['billed'] ?? '0.00';
                $row['received'] = $finance[$y->name]['received'] ?? '0.00';
            }

            return $row;
        })->values()->all();

        $columns = [$this->col('year', 'Academic year')];
        $series = [];

        if ($enrolments !== null) {
            array_push($columns, $this->col('enrolments', 'Enrolments', 'number'), $this->col('new', 'New to the school', 'number'));
            $series[] = ['key' => 'enrolments', 'label' => 'Enrolments'];
        }

        if ($attendance !== null) {
            $columns[] = $this->col('attendance', 'Student attendance', 'percent');
        }

        if ($finance !== null) {
            array_push($columns, $this->col('billed', 'Fees billed', 'money'), $this->col('received', 'Money received', 'money'));
        }

        return [
            'columns' => $columns,
            'rows' => $rows,
            'period' => $this->period(null, null, 'Every academic year'),
            'scope' => [$scope->label(true)],
            'chart' => $series === [] ? null : ['type' => 'line', 'x' => 'year', 'series' => $series],
            'currency' => $finance !== null ? $this->financeSettings->currency() : null,
            'notes' => array_values(array_filter([
                count($columns) === 1 ? 'Your permissions do not include any of the figures this report compares.' : null,
                'Columns appear for the areas your permissions allow (students, attendance, finance).',
            ])),
        ];
    }

    /** @return array<int, float|null> attendance rate per academic year id */
    private function attendanceByYear(ReportScope $scope): array
    {
        $sessions = $scope->classes(DB::table('attendance_sessions')->where('attendance_sessions.school_id', $this->context->idOrFail()), 'attendance_sessions.school_class_id', 'attendance_sessions.class_stream_id');

        return $sessions->join('academic_terms', 'academic_terms.id', '=', 'attendance_sessions.academic_term_id')
            ->join('student_attendance', 'student_attendance.attendance_session_id', '=', 'attendance_sessions.id')
            ->groupBy('academic_terms.academic_year_id')
            ->selectRaw('academic_terms.academic_year_id as year_id, SUM(student_attendance.status IN (?, ?)) as attended, COUNT(*) as total', [AttendanceStatus::Present->value, AttendanceStatus::Late->value])
            ->get()->mapWithKeys(fn ($r) => [(int) $r->year_id => $this->rate((int) $r->attended, (int) $r->total)])->all();
    }
}
