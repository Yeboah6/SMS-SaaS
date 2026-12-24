<?php

namespace App\Services\Academic;

use App\Enums\People\EmploymentStatus;
use App\Enums\People\EnrolmentStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\PromotionBatch;
use App\Models\Academic\StudentPromotion;
use App\Models\Academic\TeachingAssignment;
use App\Models\Academic\TimetableEntry;
use App\Models\Examinations\Examination;
use App\Models\People\StaffMember;
use App\Models\People\StudentEnrolment;
use App\Models\User;
use App\Services\Attendance\AttendanceSummary;
use App\Services\Examinations\ResultsQuery;
use Illuminate\Support\Facades\DB;

/**
 * Academic reports, computed from the school's own records only (registers, published results, promotions,
 * assignments, timetables). Class-level reports respect the user's teaching scope.
 */
class AcademicReports
{
    public function __construct(
        private readonly AttendanceSummary $attendance,
        private readonly ResultsQuery $results,
    ) {}

    /**
     * Attendance per class (or stream), or per student of one class.
     *
     * @param  array{from?: string|null, to?: string|null, term?: int|null, class?: int|null, stream?: int|null}  $filters
     * @return array<string, mixed>
     */
    public function studentAttendance(User $actor, array $filters): array
    {
        $scope = TeacherScope::for($actor);
        $classIds = $scope->classIds();

        if (! empty($filters['class'])) {
            if ($classIds !== null && ! in_array((int) $filters['class'], $classIds, true)) {
                return ['classes' => [], 'students' => []];
            }

            $enrolments = StudentEnrolment::query()->where('school_class_id', $filters['class'])
                ->when(! empty($filters['stream']), fn ($q) => $q->where('class_stream_id', $filters['stream']))
                ->when(! empty($filters['term']), fn ($q) => $q->where('academic_year_id', AcademicTerm::query()->whereKey($filters['term'])->value('academic_year_id')))
                ->where('status', EnrolmentStatus::Active->value)
                ->with('student:id,public_id,first_name,middle_name,last_name,admission_number,deleted_at')
                ->get(['id', 'student_id', 'class_stream_id']);
            $summary = $this->attendance->students($enrolments->pluck('student_id')->map(fn ($id) => (int) $id)->all(), $filters['from'] ?? null, $filters['to'] ?? null, $filters['term'] ?? null);

            return [
                'classes' => $this->attendance->classes([(int) $filters['class']], $filters['from'] ?? null, $filters['to'] ?? null, $filters['term'] ?? null),
                'students' => $enrolments->map(fn (StudentEnrolment $e) => [
                    'id' => $e->student?->public_id,
                    'name' => $e->student?->full_name,
                    'admissionNumber' => $e->student?->admission_number,
                ] + ($summary[(int) $e->student_id] ?? $this->attendance->summarise([])))
                    ->sortBy('name')->values()->all(),
            ];
        }

        return ['classes' => $this->attendance->classes($classIds, $filters['from'] ?? null, $filters['to'] ?? null, $filters['term'] ?? null), 'students' => []];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function staffAttendance(?string $from, ?string $to): array
    {
        $summary = $this->attendance->staff($from, $to);
        $staff = StaffMember::query()->whereIn('id', array_keys($summary) ?: [0])->orderBy('last_name')->orderBy('first_name')
            ->get(['id', 'public_id', 'first_name', 'middle_name', 'last_name', 'staff_number', 'category', 'job_title']);

        return $staff->map(fn (StaffMember $s) => [
            'id' => $s->public_id,
            'name' => $s->full_name,
            'staffNumber' => $s->staff_number,
            'jobTitle' => $s->job_title,
        ] + $summary[(int) $s->getKey()])->values()->all();
    }

    /**
     * Performance of a published examination by class and subject (class, subject and exam result reports).
     *
     * @return array<string, mixed>|null
     */
    public function performance(User $actor, Examination $examination): ?array
    {
        $summary = $this->results->summary($actor, $examination);

        if ($summary === null) {
            return null;
        }

        $rows = collect($summary['rows']);
        $byClass = $rows->groupBy('classId')->map(fn ($group) => [
            'class' => $group->first()['class'],
            'subjects' => $group->count(),
            'results' => $group->sum('count'),
            'mean' => $this->weightedMean($group),
            'passRate' => $this->passRate($group),
        ])->values()->all();
        $bySubject = $rows->groupBy('subjectId')->map(fn ($group) => [
            'subject' => $group->first()['subject'],
            'classes' => $group->count(),
            'results' => $group->sum('count'),
            'mean' => $this->weightedMean($group),
            'passRate' => $this->passRate($group),
        ])->sortBy('subject')->values()->all();

        return ['rows' => $summary['rows'], 'byClass' => $byClass, 'bySubject' => $bySubject, 'overall' => $summary['overall'], 'publication' => $summary['publication']];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function promotions(?int $yearId): array
    {
        $batches = PromotionBatch::query()->when($yearId, fn ($q) => $q->where('from_academic_year_id', $yearId))
            ->with(['fromYear:id,name', 'toYear:id,name', 'fromClass:id,name', 'performer:id,name'])
            ->latest('performed_at')->limit(100)->get();

        $byClass = StudentPromotion::query()->whereIn('promotion_batch_id', $batches->modelKeys() ?: [0])
            ->groupBy('promotion_batch_id', 'from_school_class_id', 'decision')
            ->get(['promotion_batch_id', 'from_school_class_id', 'decision', DB::raw('COUNT(*) as total')])
            ->groupBy('promotion_batch_id');
        $classNames = DB::table('school_classes')->whereIn('id', $byClass->flatten(1)->pluck('from_school_class_id')->unique()->all() ?: [0])->pluck('name', 'id');

        return $batches->map(fn (PromotionBatch $b) => [
            'id' => $b->public_id,
            'from' => $b->fromYear?->name,
            'to' => $b->toYear?->name,
            'class' => $b->fromClass?->name,
            'promoted' => $b->promoted_count,
            'repeated' => $b->repeated_count,
            'graduated' => $b->graduated_count,
            'excluded' => $b->excluded_count,
            'performedBy' => $b->performer?->name,
            'performedAt' => $b->performed_at?->toIso8601String(),
            'classes' => ($byClass[$b->getKey()] ?? collect())->groupBy('from_school_class_id')->map(fn ($rows, $classId) => [
                'class' => $classNames[$classId] ?? null,
            ] + $rows->mapWithKeys(fn ($r) => [$r->decision->value => (int) $r->total])->all())->values()->all(),
        ])->values()->all();
    }

    /**
     * Teaching load: open assignments and timetabled lessons per week for each active teacher.
     *
     * @return array<int, array<string, mixed>>
     */
    public function teachingLoad(?AcademicTerm $term): array
    {
        $teachers = StaffMember::query()->teachers()->where('employment_status', EmploymentStatus::Active->value)
            ->orderBy('last_name')->orderBy('first_name')
            ->get(['id', 'public_id', 'first_name', 'middle_name', 'last_name', 'staff_number']);
        $assignments = TeachingAssignment::query()->open()->whereIn('staff_member_id', $teachers->modelKeys() ?: [0])
            ->with(['schoolClass:id,name', 'stream:id,name', 'subject:id,name'])->get()->groupBy('staff_member_id');
        $lessons = $term === null ? collect() : TimetableEntry::query()->where('academic_term_id', $term->getKey())
            ->whereNotNull('staff_member_id')->groupBy('staff_member_id')->pluck(DB::raw('COUNT(*)'), 'staff_member_id');
        $classTeacherOf = DB::table('school_classes')->whereIn('class_teacher_id', $teachers->modelKeys() ?: [0])->get(['class_teacher_id', 'name'])->groupBy('class_teacher_id');

        return $teachers->map(fn (StaffMember $t) => [
            'id' => $t->public_id,
            'name' => $t->full_name,
            'staffNumber' => $t->staff_number,
            'assignments' => ($assignments[$t->getKey()] ?? collect())->count(),
            'classes' => ($assignments[$t->getKey()] ?? collect())->map(fn (TeachingAssignment $a) => trim(($a->schoolClass?->name ?? '').' '.($a->stream?->name ?? '')))->unique()->values()->all(),
            'subjects' => ($assignments[$t->getKey()] ?? collect())->map(fn (TeachingAssignment $a) => $a->subject?->name ?? 'All subjects')->unique()->values()->all(),
            'classTeacherOf' => ($classTeacherOf[$t->getKey()] ?? collect())->pluck('name')->all(),
            'lessonsPerWeek' => (int) ($lessons[$t->getKey()] ?? 0),
        ])->values()->all();
    }

    /**
     * Lessons per week for each class (and stream) in a term.
     *
     * @return array<int, array<string, mixed>>
     */
    public function timetableCoverage(AcademicTerm $term): array
    {
        return TimetableEntry::query()->where('academic_term_id', $term->getKey())
            ->join('school_classes', 'school_classes.id', '=', 'timetable_entries.school_class_id')
            ->leftJoin('class_streams', 'class_streams.id', '=', 'timetable_entries.class_stream_id')
            ->groupBy('timetable_entries.school_class_id', 'timetable_entries.class_stream_id', 'school_classes.name', 'school_classes.level', 'class_streams.name')
            ->orderBy('school_classes.level')->orderBy('school_classes.name')
            ->get([
                'timetable_entries.school_class_id', 'school_classes.name as class_name', 'class_streams.name as stream_name',
                DB::raw('COUNT(*) as lessons'), DB::raw('COUNT(DISTINCT timetable_entries.subject_id) as subjects'),
                DB::raw('SUM(timetable_entries.staff_member_id IS NULL) as without_teacher'),
            ])
            ->map(fn ($row) => [
                'class' => trim($row->class_name.' '.($row->stream_name ?? '')),
                'lessons' => (int) $row->lessons,
                'subjects' => (int) $row->subjects,
                'withoutTeacher' => (int) $row->without_teacher,
            ])->values()->all();
    }

    private function weightedMean($group): ?string
    {
        $scored = $group->filter(fn ($r) => $r['mean'] !== null);
        $count = $scored->sum('scored');

        return $count === 0 ? null : number_format($scored->sum(fn ($r) => (float) $r['mean'] * $r['scored']) / $count, 2, '.', '');
    }

    private function passRate($group): ?float
    {
        $graded = $group->filter(fn ($r) => $r['passRate'] !== null);
        $count = $graded->sum('count');

        return $count === 0 ? null : round($graded->sum(fn ($r) => $r['passRate'] * $r['count']) / $count, 1);
    }
}
