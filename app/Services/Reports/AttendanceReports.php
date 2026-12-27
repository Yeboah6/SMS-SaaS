<?php

namespace App\Services\Reports;

use App\Enums\Academic\AttendanceStatus;
use App\Enums\People\EnrolmentStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicTerm;
use App\Models\People\StaffMember;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Services\Attendance\AttendanceSummary;
use App\Services\Reports\Concerns\BuildsReports;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 14 attendance reports from the registers (Phase 10). Rates use AttendanceSummary::summarise(): present and
 * late count as attended, over every mark recorded. Only registers that were actually taken count, so school days,
 * holidays and closure days without a register never lower a rate. Registers follow ReportScope (TeacherScope).
 */
class AttendanceReports
{
    use BuildsReports;

    public function __construct(
        private readonly AttendanceSummary $summary,
        private readonly SchoolContext $context,
    ) {}

    /** Registers and marks grouped by day, week or month. */
    public function byPeriod(ReportScope $scope, array $filters): array
    {
        [$from, $to, $label] = $this->termOrRange($filters);
        $group = in_array($filters['group'] ?? null, ['day', 'week', 'month'], true) ? $filters['group'] : 'week';
        $key = match ($group) {
            'day' => 'attendance_sessions.session_date',
            'week' => 'DATE_SUB(attendance_sessions.session_date, INTERVAL WEEKDAY(attendance_sessions.session_date) DAY)',
            'month' => "DATE_FORMAT(attendance_sessions.session_date, '%Y-%m')",
        };
        $sessions = $this->sessions($scope, $filters, $from, $to);
        $registers = (clone $sessions)->selectRaw("{$key} as period, COUNT(*) as total")->groupBy('period')->pluck('total', 'period');
        $marks = (clone $sessions)->join('student_attendance', 'student_attendance.attendance_session_id', '=', 'attendance_sessions.id')
            ->selectRaw("{$key} as period, student_attendance.status as mark, COUNT(*) as total")->groupBy('period', 'mark')->get()->groupBy('period');

        $rows = $registers->keys()->sort()->values()->map(fn ($period) => $this->row(
            ['period' => match ($group) {
                'day' => Carbon::parse($period)->format('D j M Y'),
                'week' => 'Week of '.Carbon::parse($period)->format('j M Y'),
                'month' => Carbon::createFromFormat('Y-m', $period)->format('F Y'),
            }, 'registers' => (int) $registers[$period]],
            ($marks[$period] ?? collect())->mapWithKeys(fn ($m) => [$m->mark => (int) $m->total])->all(),
        ))->all();

        return [
            'columns' => [$this->col('period', ucfirst($group)), $this->col('registers', 'Registers', 'number'), ...$this->markColumns()],
            'rows' => $rows,
            'totals' => $this->totals($rows, 'period'),
            'period' => $this->period($from, $to, $label),
            'scope' => [$scope->label(), $filters['class'] ?? null ? 'One class' : 'Every class in scope'],
            'chart' => ['type' => 'line', 'x' => 'period', 'series' => [['key' => 'rate', 'label' => 'Attendance rate (%)'], ['key' => 'late', 'label' => 'Late']]],
            'notes' => ['Rate: present and late marks over all marks recorded.'],
        ];
    }

    /** Each class and stream register: registers taken, marks and rate (AttendanceSummary::classes()). */
    public function byClass(ReportScope $scope, array $filters): array
    {
        [$from, $to, $label] = $this->termOrRange($filters);
        $teacher = $scope->teacher();
        $rows = collect($this->summary->classes($scope->classIds(), $from, $to))
            ->filter(fn ($r) => $scope->academicAll() || $teacher->covers($r['classId'], $r['streamId'], null, true))
            ->map(fn ($r) => $this->row(['class' => $r['name'], 'registers' => $r['registers']], $r['counts']))->values()->all();

        return [
            'columns' => [$this->col('class', 'Class / stream'), $this->col('registers', 'Registers', 'number'), ...$this->markColumns()],
            'rows' => $rows,
            'totals' => $this->totals($rows, 'class'),
            'period' => $this->period($from, $to, $label),
            'scope' => [$scope->label()],
            'chart' => ['type' => 'bar', 'x' => 'class', 'series' => [['key' => 'rate', 'label' => 'Attendance rate (%)']]],
        ];
    }

    /** Each student of one class (or stream). */
    public function byStudent(ReportScope $scope, array $filters, ?array $page): array
    {
        [$from, $to, $label] = $this->termOrRange($filters);
        $columns = [$this->col('name', 'Student'), $this->col('admission', 'Admission no.'), ...$this->markColumns()];

        if (empty($filters['class'])) {
            return ['columns' => $columns, 'rows' => [], 'period' => $this->period($from, $to, $label), 'scope' => [$scope->label()], 'notes' => ['Choose a class to list its students.']];
        }

        $enrolments = $scope->classes(StudentEnrolment::query()->where('school_class_id', $filters['class'])->where('status', EnrolmentStatus::Active->value))
            ->when($filters['stream'] ?? null, fn ($q, $id) => $q->where('class_stream_id', $id))
            ->with('student:id,first_name,middle_name,last_name,admission_number,deleted_at')->get(['id', 'student_id']);
        $marks = $this->summary->students($enrolments->pluck('student_id')->map(fn ($id) => (int) $id)->all(), $from, $to);
        $rows = $enrolments->filter(fn ($e) => $e->student !== null)->sortBy(fn ($e) => $e->student->last_name.' '.$e->student->first_name)
            ->map(fn ($e) => $this->row(['name' => $e->student->full_name, 'admission' => $e->student->admission_number], $marks[(int) $e->student_id]['counts'] ?? []))
            ->values()->all();

        return [
            'columns' => $columns,
            ...$this->pageArray($rows, $page),
            'totals' => $this->totals($rows, 'name'),
            'period' => $this->period($from, $to, $label),
            'scope' => [$scope->label(), 'Students currently enrolled'],
        ];
    }

    /** Students whose attendance rate is below the threshold (with enough marks to judge). */
    public function frequentAbsences(ReportScope $scope, array $filters, ?array $page): array
    {
        [$from, $to, $label] = $this->termOrRange($filters);
        $below = (float) config('reports.frequent_absence.rate_below');
        $minimum = (int) config('reports.frequent_absence.minimum_marks');
        $marks = $this->sessions($scope, $filters, $from, $to)
            ->join('student_attendance', 'student_attendance.attendance_session_id', '=', 'attendance_sessions.id')
            ->selectRaw('student_attendance.student_id as student_id, student_attendance.status as mark, COUNT(*) as total')
            ->groupBy('student_attendance.student_id', 'student_attendance.status')->get()->groupBy('student_id');
        $flagged = $marks->map(fn ($ofStudent, $id) => ['studentId' => (int) $id] + $this->summary->summarise($ofStudent->mapWithKeys(fn ($m) => [$m->mark => (int) $m->total])->all()))
            ->filter(fn ($s) => $s['total'] >= $minimum && $s['rate'] !== null && $s['rate'] < $below)->sortBy('rate')->values();
        $students = Student::withTrashed()->whereKey($flagged->pluck('studentId'))->with('currentEnrolment.schoolClass:id,name')
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'admission_number'])->keyBy('id');
        $rows = $flagged->map(fn ($s) => $this->row([
            'name' => $students->get($s['studentId'])?->full_name, 'admission' => $students->get($s['studentId'])?->admission_number,
            'class' => $students->get($s['studentId'])?->currentEnrolment?->schoolClass?->name,
        ], $s['counts']))->all();

        return [
            'columns' => [$this->col('name', 'Student'), $this->col('admission', 'Admission no.'), $this->col('class', 'Class'), ...$this->markColumns()],
            ...$this->pageArray($rows, $page),
            'period' => $this->period($from, $to, $label),
            'scope' => [$scope->label()],
            'notes' => ["Attendance rate below {$below} % with at least {$minimum} marks recorded."],
        ];
    }

    /** Staff attendance per staff member (needs staff_attendance.view as well). */
    public function staff(ReportScope $scope, array $filters): array
    {
        [$from, $to, $label] = $this->termOrRange($filters);
        $summary = $this->summary->staff($from, $to);
        $staff = StaffMember::withTrashed()->whereKey(array_keys($summary))->orderBy('last_name')->orderBy('first_name')
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'staff_number', 'job_title', 'category']);
        $rows = $staff->map(fn (StaffMember $s) => $this->row([
            'name' => trim($s->first_name.' '.$s->last_name), 'number' => $s->staff_number, 'role' => $s->job_title,
            'category' => $s->category?->label(),
        ], $summary[$s->id]['counts']))->values()->all();

        return [
            'columns' => [$this->col('name', 'Staff member'), $this->col('number', 'Staff no.'), $this->col('role', 'Job title'), $this->col('category', 'Category'), ...$this->markColumns()],
            'rows' => $rows,
            'totals' => $this->totals($rows, 'name'),
            'period' => $this->period($from, $to, $label),
            'scope' => ['Whole school (staff attendance)'],
        ];
    }

    /** Attendance rate of each term, for students and (with staff_attendance.view) staff. */
    public function termComparison(ReportScope $scope): array
    {
        $sessions = $scope->classes(DB::table('attendance_sessions')->where('attendance_sessions.school_id', $this->context->idOrFail()), 'attendance_sessions.school_class_id', 'attendance_sessions.class_stream_id');
        $marks = (clone $sessions)->join('student_attendance', 'student_attendance.attendance_session_id', '=', 'attendance_sessions.id')
            ->selectRaw('attendance_sessions.academic_term_id as term_id, student_attendance.status as mark, COUNT(*) as total')
            ->groupBy('attendance_sessions.academic_term_id', 'student_attendance.status')->get()->groupBy('term_id');
        $registers = (clone $sessions)->selectRaw('academic_term_id, COUNT(*) as total')->groupBy('academic_term_id')->pluck('total', 'academic_term_id');
        $withStaff = $scope->user()->hasPermissionTo(Permission::StaffAttendanceView->value);
        $staffMarks = $withStaff ? $this->staffMarksByTerm($registers->keys()->all()) : collect();
        $rows = AcademicTerm::query()->whereIn('id', $registers->keys())->with('academicYear:id,name')->orderBy('start_date')->get()
            ->map(function (AcademicTerm $t) use ($marks, $registers, $withStaff, $staffMarks) {
                $students = $this->summary->summarise(($marks[$t->id] ?? collect())->mapWithKeys(fn ($m) => [$m->mark => (int) $m->total])->all());
                $row = ['term' => trim($t->name.' '.$t->academicYear?->name), 'registers' => (int) $registers[$t->id], 'marks' => $students['total'], 'rate' => $students['rate']];

                if ($withStaff) {
                    $row['staffRate'] = $this->summary->summarise(($staffMarks[$t->id] ?? collect())->mapWithKeys(fn ($m) => [$m->mark => (int) $m->total])->all())['rate'];
                }

                return $row;
            })->values()->all();

        return [
            'columns' => [$this->col('term', 'Term'), $this->col('registers', 'Registers', 'number'), $this->col('marks', 'Student marks', 'number'),
                $this->col('rate', 'Student attendance', 'percent'), ...($withStaff ? [$this->col('staffRate', 'Staff attendance', 'percent')] : [])],
            'rows' => $rows,
            'period' => $this->period(null, null, 'Every term with registers'),
            'scope' => [$scope->label()],
            'chart' => ['type' => 'line', 'x' => 'term', 'series' => [['key' => 'rate', 'label' => 'Student attendance (%)'], ...($withStaff ? [['key' => 'staffRate', 'label' => 'Staff attendance (%)']] : [])]],
        ];
    }

    /** Staff marks of each term (by date within the term), in one grouped query. */
    private function staffMarksByTerm(array $termIds)
    {
        $school = $this->context->idOrFail();

        return DB::table('staff_attendance')
            ->join('academic_terms', function ($join) {
                $join->on('staff_attendance.attendance_date', '>=', 'academic_terms.start_date')
                    ->on('staff_attendance.attendance_date', '<=', 'academic_terms.end_date');
            })
            ->where('staff_attendance.school_id', $school)->where('academic_terms.school_id', $school)
            ->whereIn('academic_terms.id', $termIds)
            ->selectRaw('academic_terms.id as term_id, staff_attendance.status as mark, COUNT(*) as total')
            ->groupBy('academic_terms.id', 'staff_attendance.status')->get()->groupBy('term_id');
    }

    /** Registers of the period the user may report on, optionally of one class or stream. */
    private function sessions(ReportScope $scope, array $filters, ?string $from, ?string $to)
    {
        $query = DB::table('attendance_sessions')
            ->where('attendance_sessions.school_id', $this->context->idOrFail())
            ->when($from, fn ($q) => $q->where('attendance_sessions.session_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('attendance_sessions.session_date', '<=', $to))
            ->when($filters['class'] ?? null, fn ($q, $id) => $q->where('attendance_sessions.school_class_id', $id))
            ->when($filters['stream'] ?? null, fn ($q, $id) => $q->where('attendance_sessions.class_stream_id', $id));

        return $scope->classes($query, 'attendance_sessions.school_class_id', 'attendance_sessions.class_stream_id');
    }

    /** The chosen term or dates; without either, the current term, else the last 30 days. */
    private function termOrRange(array $filters): array
    {
        if (empty($filters['term']) && empty($filters['year']) && empty($filters['from']) && empty($filters['to'])) {
            $term = AcademicTerm::query()->active()->first();

            if ($term !== null) {
                $filters['term'] = $term->getKey();
            }
        }

        return $this->range($filters, 30);
    }

    private function markColumns(): array
    {
        return [
            ...array_map(fn (AttendanceStatus $s) => $this->col($s->value, $s->label(), 'number'), AttendanceStatus::cases()),
            $this->col('total', 'Marks', 'number'), $this->col('rate', 'Attendance', 'percent'),
        ];
    }

    /** A row with every mark count, the total and the rate from AttendanceSummary::summarise(). */
    private function row(array $row, array $counts): array
    {
        $summary = $this->summary->summarise($counts);

        return $row + $summary['counts'] + ['total' => $summary['total'], 'rate' => $summary['rate']];
    }

    private function totals(array $rows, string $labelKey): array
    {
        $counts = [];

        foreach (AttendanceStatus::values() as $status) {
            $counts[$status] = array_sum(array_column($rows, $status));
        }

        $summary = $this->summary->summarise($counts);
        $totals = [$labelKey => 'Total'] + $summary['counts'] + ['total' => $summary['total'], 'rate' => $summary['rate']];

        if ($rows !== [] && array_key_exists('registers', $rows[0])) {
            $totals['registers'] = array_sum(array_column($rows, 'registers'));
        }

        return $totals;
    }
}
