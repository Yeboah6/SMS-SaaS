<?php

namespace App\Services\Reports;

use App\Enums\People\AdmissionSource;
use App\Enums\People\EnrolmentStatus;
use App\Enums\People\Gender;
use App\Enums\People\GuardianRelationship;
use App\Enums\People\StudentStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\People\GuardianStudent;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Services\Academic\StudentReach;
use App\Services\Reports\Concerns\BuildsReports;
use App\Services\Subscriptions\CapacityService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Phase 14 student reports, from the student and enrolment records (Phase 9). Counts follow ReportScope (StudentReach):
 * a teacher only counts students enrolled in the classes they teach. Deleted student records are not counted.
 * "Active" uses the same rule as the capacity count (ActiveStudentCounter): an active enrolment and an active or
 * suspended record.
 */
class StudentReports
{
    use BuildsReports;

    public function __construct(
        private readonly StudentReach $reach,
        private readonly CapacityService $capacity,
        private readonly SchoolContext $context,
    ) {}

    /** Every student record by status, split by gender. */
    public function population(ReportScope $scope): array
    {
        $counts = $this->students($scope)->selectRaw('status, gender, COUNT(*) as total')->groupBy('status', 'gender')->get();
        $rows = [];

        foreach (StudentStatus::cases() as $status) {
            $of = $counts->filter(fn ($r) => $this->value($r->status) === $status->value);
            $rows[] = [
                'status' => $status->label(),
                'female' => (int) $of->filter(fn ($r) => $this->value($r->gender) === Gender::Female->value)->sum('total'),
                'male' => (int) $of->filter(fn ($r) => $this->value($r->gender) === Gender::Male->value)->sum('total'),
                'unrecorded' => (int) $of->filter(fn ($r) => $r->gender === null)->sum('total'),
                'total' => (int) $of->sum('total'),
            ];
        }

        $active = collect($rows)->firstWhere('status', StudentStatus::Active->label());

        return [
            'columns' => [$this->col('status', 'Status'), $this->col('female', 'Female', 'number'), $this->col('male', 'Male', 'number'),
                $this->col('unrecorded', 'Gender not recorded', 'number'), $this->col('total', 'Students', 'number')],
            'rows' => $rows,
            'totals' => ['status' => 'All records', 'female' => array_sum(array_column($rows, 'female')), 'male' => array_sum(array_column($rows, 'male')),
                'unrecorded' => array_sum(array_column($rows, 'unrecorded')), 'total' => array_sum(array_column($rows, 'total'))],
            'summary' => [
                ['label' => 'Active students', 'value' => (string) $active['total']],
                ['label' => 'Female (active)', 'value' => $this->share($active['female'], $active['total'])],
                ['label' => 'Male (active)', 'value' => $this->share($active['male'], $active['total'])],
            ],
            'period' => $this->period(null, null, 'Today'),
            'scope' => [$scope->label(true)],
            'chart' => ['type' => 'bar', 'x' => 'status', 'series' => [['key' => 'total', 'label' => 'Students']]],
        ];
    }

    /** Active enrolments of an academic year by class and stream, with gender and the class capacity. */
    public function byClass(ReportScope $scope, array $filters): array
    {
        $year = $this->year($filters);

        if ($year === null) {
            return $this->empty('No academic year has been set up yet.');
        }

        $query = StudentEnrolment::query()
            ->join('students', 'students.id', '=', 'student_enrolments.student_id')
            ->join('school_classes', 'school_classes.id', '=', 'student_enrolments.school_class_id')
            ->leftJoin('class_streams', 'class_streams.id', '=', 'student_enrolments.class_stream_id')
            ->where('student_enrolments.academic_year_id', $year->getKey())
            ->where('student_enrolments.status', EnrolmentStatus::Active->value)
            ->whereNull('students.deleted_at')
            ->when($filters['class'] ?? null, fn ($q, $id) => $q->where('student_enrolments.school_class_id', $id))
            ->when($filters['stream'] ?? null, fn ($q, $id) => $q->where('student_enrolments.class_stream_id', $id));
        $scope->enrolments($query, 'student_enrolments.school_class_id', 'student_enrolments.class_stream_id');

        $rows = $query->groupBy('student_enrolments.school_class_id', 'student_enrolments.class_stream_id', 'school_classes.name', 'school_classes.level', 'class_streams.name', 'school_classes.capacity', 'class_streams.capacity')
            ->orderBy('school_classes.level')->orderBy('school_classes.name')->orderBy('class_streams.name')
            ->get([
                'school_classes.name as class_name', 'class_streams.name as stream_name', 'school_classes.capacity as class_capacity', 'class_streams.capacity as stream_capacity',
                DB::raw("SUM(students.gender = 'female') as female"), DB::raw("SUM(students.gender = 'male') as male"), DB::raw('COUNT(*) as total'),
            ])
            ->map(function ($r) {
                $capacity = $r->stream_name !== null ? $r->stream_capacity : $r->class_capacity;

                return [
                    'class' => trim($r->class_name.' '.($r->stream_name ?? '')),
                    'female' => (int) $r->female, 'male' => (int) $r->male, 'total' => (int) $r->total,
                    'capacity' => $capacity !== null ? (int) $capacity : null,
                    'used' => $capacity ? $this->rate((int) $r->total, (int) $capacity) : null,
                ];
            })->values()->all();

        return [
            'columns' => [$this->col('class', 'Class / stream'), $this->col('female', 'Female', 'number'), $this->col('male', 'Male', 'number'),
                $this->col('total', 'Students', 'number'), $this->col('capacity', 'Class capacity', 'number'), $this->col('used', 'Capacity used', 'percent')],
            'rows' => $rows,
            'totals' => ['class' => 'Total', 'female' => array_sum(array_column($rows, 'female')), 'male' => array_sum(array_column($rows, 'male')), 'total' => array_sum(array_column($rows, 'total'))],
            'period' => $this->period($year->start_date->toDateString(), $year->end_date->toDateString(), $year->name),
            'scope' => [$scope->label(true), 'Active enrolments'],
            'chart' => ['type' => 'bar', 'x' => 'class', 'series' => [['key' => 'total', 'label' => 'Students']]],
        ];
    }

    /** For each term of a year: students enrolled when it started and ended, who joined and who left during it. */
    public function byTerm(ReportScope $scope, array $filters): array
    {
        $year = $this->year($filters);

        if ($year === null) {
            return $this->empty('No academic year has been set up yet.');
        }

        $rows = AcademicTerm::query()->where('academic_year_id', $year->getKey())->orderBy('term_number')->get()->map(function (AcademicTerm $term) use ($scope, $year) {
            $start = $term->start_date->toDateString();
            $end = $term->end_date->toDateString();
            $query = StudentEnrolment::query()->join('students', 'students.id', '=', 'student_enrolments.student_id')
                ->where('student_enrolments.academic_year_id', $year->getKey())->whereNull('students.deleted_at');
            $scope->enrolments($query, 'student_enrolments.school_class_id', 'student_enrolments.class_stream_id');
            $counts = $query->selectRaw(
                'SUM(enrolled_on <= ? AND (ended_on IS NULL OR ended_on >= ?)) as at_start, SUM(enrolled_on <= ? AND (ended_on IS NULL OR ended_on >= ?)) as at_end, '
                .'SUM(enrolled_on > ? AND enrolled_on <= ?) as joined, SUM(ended_on >= ? AND ended_on <= ?) as left_count',
                [$start, $start, $end, $end, $start, $end, $start, $end],
            )->first();

            return [
                'term' => $term->name, 'from' => $start, 'to' => $end,
                'start' => (int) $counts->at_start, 'end' => (int) $counts->at_end, 'joined' => (int) $counts->joined, 'left' => (int) $counts->left_count,
            ];
        })->all();

        return [
            'columns' => [$this->col('term', 'Term'), $this->col('from', 'Starts', 'date'), $this->col('to', 'Ends', 'date'), $this->col('start', 'Enrolled at start', 'number'),
                $this->col('joined', 'Joined during term', 'number'), $this->col('left', 'Left during term', 'number'), $this->col('end', 'Enrolled at end', 'number')],
            'rows' => $rows,
            'period' => $this->period($year->start_date->toDateString(), $year->end_date->toDateString(), $year->name),
            'scope' => [$scope->label(true)],
            'notes' => ['"Left" counts enrolments that ended in the term, including the end of the year for promoted students.'],
        ];
    }

    /** Students admitted in a period, by month and admission source. */
    public function admissions(ReportScope $scope, array $filters): array
    {
        [$from, $to, $label] = $this->range($filters, 365);
        $counts = $this->students($scope)
            ->whereNotNull('admission_date')->where('status', '!=', StudentStatus::Applicant->value)
            ->when($from, fn ($q) => $q->where('admission_date', '>=', $from))->when($to, fn ($q) => $q->where('admission_date', '<=', $to))
            ->selectRaw("DATE_FORMAT(admission_date, '%Y-%m') as month, admission_source, COUNT(*) as total")
            ->groupBy('month', 'admission_source')->orderBy('month')->get();
        $sources = AdmissionSource::cases();
        $rows = $counts->groupBy('month')->map(function ($ofMonth, $month) use ($sources) {
            $row = ['month' => $month];

            foreach ($sources as $source) {
                $row[$source->value] = (int) $ofMonth->filter(fn ($r) => $this->value($r->admission_source) === $source->value)->sum('total');
            }

            return $row + ['unrecorded' => (int) $ofMonth->whereNull('admission_source')->sum('total'), 'total' => (int) $ofMonth->sum('total')];
        })->values()->all();
        $totals = ['month' => 'Total', 'unrecorded' => array_sum(array_column($rows, 'unrecorded')), 'total' => array_sum(array_column($rows, 'total'))];

        foreach ($sources as $source) {
            $totals[$source->value] = array_sum(array_column($rows, $source->value));
        }

        return [
            'columns' => [$this->col('month', 'Month'), ...array_map(fn (AdmissionSource $s) => $this->col($s->value, $s->label(), 'number'), $sources),
                $this->col('unrecorded', 'Not recorded', 'number'), $this->col('total', 'Admitted', 'number')],
            'rows' => $rows,
            'totals' => $totals,
            'period' => $this->period($from, $to, $label),
            'scope' => [$scope->label(true), 'By admission date'],
            'chart' => ['type' => 'bar', 'x' => 'month', 'series' => [['key' => 'total', 'label' => 'Admitted']]],
        ];
    }

    /** Per academic year: enrolments, how many were new to the school or re-enrolled, and how enrolments ended. */
    public function enrolmentHistory(ReportScope $scope): array
    {
        $query = StudentEnrolment::query()
            ->join('academic_years', 'academic_years.id', '=', 'student_enrolments.academic_year_id')
            ->join('students', 'students.id', '=', 'student_enrolments.student_id')->whereNull('students.deleted_at');
        $scope->enrolments($query, 'student_enrolments.school_class_id', 'student_enrolments.class_stream_id');
        $earlier = 'EXISTS (SELECT 1 FROM student_enrolments e2 JOIN academic_years y2 ON y2.id = e2.academic_year_id '
            .'WHERE e2.student_id = student_enrolments.student_id AND e2.school_id = student_enrolments.school_id AND y2.start_date < academic_years.start_date)';
        $statuses = [EnrolmentStatus::Active, EnrolmentStatus::Completed, EnrolmentStatus::Transferred, EnrolmentStatus::Withdrawn, EnrolmentStatus::Ended];
        $select = ['academic_years.name as year', 'academic_years.start_date as start', DB::raw('COUNT(*) as total'), DB::raw("SUM({$earlier}) as continuing")];

        foreach ($statuses as $status) {
            $select[] = DB::raw("SUM(student_enrolments.status = '{$status->value}') as s_{$status->value}");
        }

        $rows = $query->groupBy('academic_years.id', 'academic_years.name', 'academic_years.start_date')->orderBy('academic_years.start_date')->get($select)
            ->map(function ($r) use ($statuses) {
                $row = ['year' => $r->year, 'total' => (int) $r->total, 'new' => (int) $r->total - (int) $r->continuing, 'continuing' => (int) $r->continuing];

                foreach ($statuses as $status) {
                    $row[$status->value] = (int) $r->{'s_'.$status->value};
                }

                return $row;
            })->values()->all();

        return [
            'columns' => [$this->col('year', 'Academic year'), $this->col('total', 'Enrolments', 'number'), $this->col('new', 'New to the school', 'number'),
                $this->col('continuing', 'Re-enrolled', 'number'),
                ...array_map(fn (EnrolmentStatus $s) => $this->col($s->value, 'Now '.strtolower($s->label()), 'number'), $statuses)],
            'rows' => $rows,
            'period' => $this->period(null, null, 'Every academic year'),
            'scope' => [$scope->label(true)],
            'chart' => ['type' => 'line', 'x' => 'year', 'series' => [['key' => 'total', 'label' => 'Enrolments'], ['key' => 'new', 'label' => 'New to the school']]],
            'notes' => ['"Re-enrolled" students also had an enrolment in an earlier academic year.'],
        ];
    }

    /** Students who transferred, withdrew or graduated in a period (by the date their status changed). */
    public function leavers(ReportScope $scope, array $filters, ?array $page): array
    {
        [$from, $to, $label] = $this->range($filters, 365);
        $statuses = [StudentStatus::Transferred->value, StudentStatus::Withdrawn->value, StudentStatus::Graduated->value];
        $status = in_array($filters['status'] ?? null, $statuses, true) ? [$filters['status']] : $statuses;
        $lastClass = '(SELECT TRIM(CONCAT(c.name, \' \', COALESCE(s.name, \'\'))) FROM student_enrolments e JOIN school_classes c ON c.id = e.school_class_id '
            .'LEFT JOIN class_streams s ON s.id = e.class_stream_id WHERE e.student_id = students.id AND e.school_id = students.school_id ORDER BY e.id DESC LIMIT 1)';
        $base = fn () => Student::query()->whereIn('status', $status)
            ->when($from, fn ($q) => $q->where('status_changed_at', '>=', $from.' 00:00:00'))->when($to, fn ($q) => $q->where('status_changed_at', '<=', $to.' 23:59:59'))
            ->tap(fn ($q) => $this->reach->restrict($scope->user(), $q));
        $counts = $base()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $result = $this->pageOf(
            $base()->select(['id', 'first_name', 'middle_name', 'last_name', 'admission_number', 'status', 'status_changed_at'])->selectRaw("{$lastClass} as last_class")
                ->orderByDesc('status_changed_at')->orderByDesc('id'),
            $page,
            fn (Student $s) => [
                'name' => $s->full_name, 'admission' => $s->admission_number, 'class' => $s->last_class,
                'status' => $s->status->value, 'date' => $s->status_changed_at?->toDateString(),
            ],
        );

        return [
            'columns' => [$this->col('name', 'Student'), $this->col('admission', 'Admission no.'), $this->col('class', 'Last class'),
                $this->col('status', 'Status', 'status'), $this->col('date', 'Date', 'date')],
            ...$result,
            'summary' => array_map(fn (string $s) => ['label' => StudentStatus::from($s)->label(), 'value' => (string) (int) ($counts[$s] ?? 0)], $statuses),
            'period' => $this->period($from, $to, $label),
            'scope' => [$scope->label(true)],
        ];
    }

    /** The subscription's student capacity against active students, and each class against its own capacity. */
    public function capacity(ReportScope $scope): array
    {
        $byClass = $this->byClass($scope, []);
        $summary = [];

        if ($scope->studentsSchoolWide()) {
            $capacity = $this->capacity->summary($this->context->schoolOrFail());
            $summary = [
                ['label' => 'Active students', 'value' => (string) ($capacity['active'] ?? '—')],
                ['label' => 'Permitted by the subscription', 'value' => $capacity['permitted'] === null ? 'Not set' : (string) $capacity['permitted']],
                ['label' => 'Places left', 'value' => $capacity['remaining'] === null ? '—' : (string) $capacity['remaining']],
                ['label' => 'Used', 'value' => $capacity['percent'] === null ? '—' : $capacity['percent'].' %'],
            ];
        }

        return array_merge($byClass, [
            'summary' => $summary,
            'chart' => ['type' => 'bar', 'x' => 'class', 'series' => [['key' => 'used', 'label' => 'Capacity used (%)']]],
            'notes' => ['Without a configured capacity the subscription figure shows "Not set": an unset capacity is never treated as unlimited.'],
        ]);
    }

    /** Guardian records, their links to the students in scope and how they are reached. */
    public function guardians(ReportScope $scope): array
    {
        $students = $this->students($scope)->where('status', StudentStatus::Active->value)->select('id');
        $links = GuardianStudent::query()->whereIn('student_id', $students);
        $byRelationship = (clone $links)->selectRaw('relationship, COUNT(*) as total, SUM(is_primary) as primaries, SUM(receives_academic) as academic, SUM(receives_financial) as financial')
            ->groupBy('relationship')->get()->keyBy(fn ($r) => $this->value($r->relationship) ?? '');
        $rows = array_map(fn (GuardianRelationship $r) => [
            'relationship' => $r->label(),
            'links' => (int) ($byRelationship[$r->value]->total ?? 0),
            'primary' => (int) ($byRelationship[$r->value]->primaries ?? 0),
            'academic' => (int) ($byRelationship[$r->value]->academic ?? 0),
            'financial' => (int) ($byRelationship[$r->value]->financial ?? 0),
        ], GuardianRelationship::cases());
        $guardians = DB::table('guardians')->where('school_id', $this->context->idOrFail())->whereNull('deleted_at')
            ->whereIn('id', (clone $links)->select('guardian_id'));
        $activeStudents = (clone $students)->count();
        $withGuardian = (clone $links)->distinct()->count('student_id');

        return [
            'columns' => [$this->col('relationship', 'Relationship'), $this->col('links', 'Links', 'number'), $this->col('primary', 'Primary contact', 'number'),
                $this->col('academic', 'Receive academic news', 'number'), $this->col('financial', 'Receive fee news', 'number')],
            'rows' => $rows,
            'totals' => ['relationship' => 'Total', 'links' => array_sum(array_column($rows, 'links')), 'primary' => array_sum(array_column($rows, 'primary')),
                'academic' => array_sum(array_column($rows, 'academic')), 'financial' => array_sum(array_column($rows, 'financial'))],
            'summary' => [
                ['label' => 'Guardians linked to active students', 'value' => (string) (clone $guardians)->count()],
                ['label' => 'With a portal account', 'value' => (string) (clone $guardians)->whereNotNull('user_id')->count()],
                ['label' => 'Active students with a guardian', 'value' => $withGuardian.' of '.$activeStudents],
                ['label' => 'Active students without a guardian', 'value' => (string) max(0, $activeStudents - $withGuardian)],
            ],
            'period' => $this->period(null, null, 'Today'),
            'scope' => [$scope->label(true), 'Active students'],
        ];
    }

    /** Student records the user may count (StudentReach), deleted records excluded by the model. */
    private function students(ReportScope $scope): Builder
    {
        return $this->reach->restrict($scope->user(), Student::query());
    }

    private function year(array $filters): ?AcademicYear
    {
        if (! empty($filters['year'])) {
            return AcademicYear::query()->find($filters['year']);
        }

        return AcademicYear::query()->active()->first() ?? AcademicYear::query()->orderByDesc('start_date')->first();
    }

    private function share(int $part, int $whole): string
    {
        $rate = $this->rate($part, $whole);

        return $rate === null ? '—' : $part.' ('.$rate.' %)';
    }

    private function value(mixed $enum): ?string
    {
        return $enum instanceof \BackedEnum ? (string) $enum->value : ($enum === null ? null : (string) $enum);
    }

    private function empty(string $note): array
    {
        return ['columns' => [], 'rows' => [], 'notes' => [$note], 'scope' => [], 'period' => null];
    }
}
