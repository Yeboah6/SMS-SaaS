<?php

namespace App\Services\Portal;

use App\Enums\Academic\ExaminationStatus;
use App\Enums\Academic\PaperMarksStatus;
use App\Enums\AcademicStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Academic\TimetableEntry;
use App\Models\Attendance\AttendanceSession;
use App\Models\Examinations\ExaminationPaper;
use App\Models\People\StaffMember;
use App\Models\People\StudentEnrolment;
use App\Models\User;
use App\Services\Academic\TeacherScope;
use App\Services\Academic\TimetableService;
use App\Services\Examinations\MarksService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Phase 12. The teacher portal's view of a teacher's own work, read through TeacherScope: classes and streams they are
 * class teacher of and their open teaching assignments, in the current school only. Nothing here reaches other classes:
 * holders of academics.all_classes are school-wide staff and use the school dashboard instead.
 */
class TeacherWorkspace
{
    public function __construct(
        private readonly TimetableService $timetable,
        private readonly MarksService $marks,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function profile(User $user): ?array
    {
        $staff = TeacherScope::for($user)->staff();

        return $staff === null ? null : [
            'id' => $staff->public_id,
            'staffNumber' => $staff->staff_number,
            'name' => $staff->full_name,
            'jobTitle' => $staff->job_title,
            'department' => $staff->department,
            'phone' => $staff->phone,
            'email' => $staff->email,
            'qualifications' => $staff->qualifications,
            'specializations' => $staff->specializations ?? [],
            'employmentType' => $staff->employment_type?->label(),
            'employmentStatus' => $staff->employment_status?->label(),
            'employmentDate' => $staff->employment_date?->toDateString(),
        ];
    }

    /**
     * One row per class (or stream) the teacher reaches, with what they do there and how many students it has.
     *
     * @return array<int, array<string, mixed>>
     */
    public function classes(User $user): array
    {
        $grants = collect(TeacherScope::for($user)->grants());

        if ($grants->isEmpty()) {
            return [];
        }

        $classes = SchoolClass::query()->whereIn('id', $grants->pluck('class')->unique())->get(['id', 'name', 'code'])->keyBy('id');
        $streams = ClassStream::query()->whereIn('id', $grants->pluck('stream')->filter()->unique())->get(['id', 'name', 'school_class_id'])->keyBy('id');
        $subjects = Subject::query()->whereIn('id', $grants->pluck('subject')->filter()->unique())->get(['id', 'name'])->keyBy('id');
        $counts = StudentEnrolment::query()->active()->whereIn('school_class_id', $classes->keys())
            ->selectRaw('school_class_id, class_stream_id, COUNT(*) as total')->groupBy('school_class_id', 'class_stream_id')->get();

        return $grants->groupBy(fn (array $g) => $g['class'].'-'.($g['stream'] ?? 0))->map(function (Collection $rows) use ($classes, $streams, $subjects, $counts) {
            $first = $rows->first();
            $class = $classes->get($first['class']);
            $stream = $first['stream'] ? $streams->get($first['stream']) : null;
            $students = $counts->where('school_class_id', $first['class'])
                ->filter(fn ($c) => $stream === null || (int) $c->class_stream_id === $stream->getKey())->sum('total');

            return [
                'key' => $first['class'].'-'.($first['stream'] ?? 0),
                'classId' => $first['class'],
                'streamId' => $first['stream'],
                'name' => trim($class?->name.' '.($stream?->name ?? '')),
                'classTeacher' => $rows->contains(fn ($g) => $g['subject'] === null),
                'subjects' => $rows->pluck('subject')->filter()->unique()->map(fn ($id) => $subjects->get($id)?->name)->filter()->sort()->values()->all(),
                'students' => (int) $students,
            ];
        })->sortBy('name')->values()->all();
    }

    /**
     * The students currently enrolled in one of the teacher's classes (or streams). 404 for any other class.
     *
     * @return array{class: array<string, mixed>, students: array<int, array<string, mixed>>}
     */
    public function classList(User $user, int $classId, ?int $streamId): array
    {
        $class = SchoolClass::query()->findOrFail($classId);
        $stream = $streamId ? ClassStream::query()->where('school_class_id', $class->getKey())->findOrFail($streamId) : null;

        abort_unless(TeacherScope::for($user)->covers($class->getKey(), $stream?->getKey(), null, true), 404);

        $enrolments = StudentEnrolment::query()->active()->where('school_class_id', $class->getKey())
            ->when($stream, fn ($q) => $q->where('class_stream_id', $stream->getKey()))
            ->with(['student:id,public_id,first_name,middle_name,last_name,admission_number,gender,status', 'stream:id,name'])->get()
            ->sortBy(fn (StudentEnrolment $e) => [$e->student?->last_name, $e->student?->first_name])->values();

        return [
            'class' => ['id' => $class->getKey(), 'streamId' => $stream?->getKey(), 'name' => trim($class->name.' '.($stream?->name ?? ''))],
            'students' => $enrolments->filter(fn (StudentEnrolment $e) => $e->student !== null)->map(fn (StudentEnrolment $e) => [
                'id' => $e->student->public_id,
                'name' => $e->student->full_name,
                'admissionNumber' => $e->student->admission_number,
                'gender' => $e->student->gender?->label(),
                'stream' => $e->stream?->name,
            ])->values()->all(),
        ];
    }

    /**
     * The teacher's own lessons this term as a weekly grid, plus today's.
     *
     * @return array<string, mixed>|null
     */
    public function timetable(User $user): ?array
    {
        $staff = TeacherScope::for($user)->staff();
        $term = AcademicTerm::query()->where('status', AcademicStatus::Active->value)->first();

        if ($staff === null || $term === null) {
            return null;
        }

        $grid = $this->timetable->grid($term, ['teacher' => $staff->getKey()]);
        $today = CarbonImmutable::today()->dayOfWeekIso;
        $lessons = $grid['lessons']->map(fn (TimetableEntry $l) => [
            'id' => $l->id,
            'day' => (int) $l->weekday,
            'period' => (int) $l->timetable_period_id,
            'class' => trim($l->schoolClass?->name.' '.($l->stream?->name ?? '')),
            'subject' => $l->subject?->name,
            'room' => $l->room?->name,
        ])->values();

        return [
            'term' => $term->name,
            'today' => $today,
            'days' => $grid['days'],
            'periods' => $grid['periods']->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'startsAt' => substr((string) $p->starts_at, 0, 5), 'endsAt' => substr((string) $p->ends_at, 0, 5), 'isBreak' => (bool) $p->is_break,
            ])->values()->all(),
            'lessons' => $lessons->all(),
            'todayLessons' => $lessons->where('day', $today)->values()->all(),
        ];
    }

    /**
     * Today's registers the teacher is expected to take: the classes and streams they are class teacher of, when they
     * may record attendance. Taking a register stays on the existing attendance page and service.
     *
     * @return array<int, array<string, mixed>>
     */
    public function attendanceTasks(User $user): array
    {
        if (! $user->hasPermissionTo(Permission::AttendanceRecord->value)) {
            return [];
        }

        $today = CarbonImmutable::today()->toDateString();
        $units = collect(TeacherScope::for($user)->grants())->whereNull('subject')->unique(fn ($g) => $g['class'].'-'.($g['stream'] ?? 0))->values();

        if ($units->isEmpty()) {
            return [];
        }

        $classes = SchoolClass::query()->whereIn('id', $units->pluck('class'))->pluck('name', 'id');
        $streams = ClassStream::query()->whereIn('id', $units->pluck('stream')->filter())->pluck('name', 'id');
        $taken = AttendanceSession::query()->where('session_date', $today)->whereIn('school_class_id', $units->pluck('class'))
            ->get(['school_class_id', 'class_stream_id'])->map(fn ($s) => $s->school_class_id.'-'.($s->class_stream_id ?? 0))->all();

        return $units->map(fn ($u) => [
            'name' => trim(($classes[$u['class']] ?? '').' '.($u['stream'] ? ($streams[$u['stream']] ?? '') : '')),
            'taken' => in_array($u['class'].'-'.($u['stream'] ?? 0), $taken, true),
            'href' => '/school/attendance/register?'.http_build_query(array_filter(['class' => $u['class'], 'stream' => $u['stream'], 'date' => $today])),
        ])->sortBy('name')->values()->all();
    }

    /**
     * Mark sheets of open examinations still waiting for this teacher (MarksService decides who may enter them).
     *
     * @return array<int, array<string, mixed>>
     */
    public function pendingMarks(User $user, int $limit = 10): array
    {
        if (! $user->hasPermissionTo(Permission::MarksEnter->value)) {
            return [];
        }

        $scope = TeacherScope::for($user);
        $staff = $scope->staff();

        if ($staff === null) {
            return [];
        }

        $classIds = array_values(array_unique(array_column($scope->grants(), 'class')));

        return ExaminationPaper::query()->where('marks_status', PaperMarksStatus::Pending->value)
            ->whereHas('examination', fn ($q) => $q->where('status', ExaminationStatus::Open->value))
            ->where(fn ($q) => $q->where('marks_teacher_id', $staff->getKey())->orWhereIn('school_class_id', $classIds ?: [0]))
            ->with(['examination:id,public_id,name,status', 'schoolClass:id,name', 'stream:id,name', 'subject:id,name'])
            ->orderBy('paper_date')->limit(200)->get()
            ->filter(fn (ExaminationPaper $p) => $this->marks->canEnter($user, $p))->take($limit)
            ->map(fn (ExaminationPaper $p) => [
                'id' => $p->public_id,
                'examination' => $p->examination?->name,
                'class' => trim($p->schoolClass?->name.' '.($p->stream?->name ?? '')),
                'subject' => $p->subject?->name,
                'date' => $p->paper_date?->toDateString(),
                'href' => "/school/examinations/{$p->examination?->public_id}/papers/{$p->public_id}/marks",
            ])->values()->all();
    }

    /**
     * Examination papers from today on in the teacher's classes, for examinations that are no longer drafts.
     *
     * @return array<int, array<string, mixed>>
     */
    public function upcomingExaminations(User $user, int $limit = 8): array
    {
        $scope = TeacherScope::for($user);

        if ($scope->staff() === null) {
            return [];
        }

        return $scope->restrictStreams(ExaminationPaper::query())
            ->whereNotNull('paper_date')->where('paper_date', '>=', CarbonImmutable::today()->toDateString())
            ->whereHas('examination', fn ($q) => $q->where('status', '!=', ExaminationStatus::Draft->value))
            ->with(['examination:id,name', 'schoolClass:id,name', 'stream:id,name', 'subject:id,name'])
            ->orderBy('paper_date')->orderBy('starts_at')->limit($limit)->get()
            ->map(fn (ExaminationPaper $p) => [
                'id' => $p->public_id,
                'examination' => $p->examination?->name,
                'class' => trim($p->schoolClass?->name.' '.($p->stream?->name ?? '')),
                'subject' => $p->subject?->name,
                'date' => $p->paper_date?->toDateString(),
                'startsAt' => $p->starts_at ? substr((string) $p->starts_at, 0, 5) : null,
                'venue' => $p->venue,
            ])->all();
    }

    public function staff(User $user): ?StaffMember
    {
        return TeacherScope::for($user)->staff();
    }
}
