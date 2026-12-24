<?php

namespace App\Http\Controllers\School\Attendance;

use App\Enums\Academic\AttendanceStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsAcademics;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Attendance\AttendanceCorrection;
use App\Models\Attendance\AttendanceSession;
use App\Models\Attendance\StudentAttendance;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Services\Academic\AcademicPolicy;
use App\Services\Academic\TeacherScope;
use App\Services\Attendance\AttendanceSummary;
use App\Services\Attendance\StudentAttendanceService;
use App\Support\PaginatedProps;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Class registers: list, take, view and correct; and a student's attendance history. */
class StudentAttendanceController extends Controller
{
    use PresentsAcademics;

    public function __construct(private readonly StudentAttendanceService $attendance, private readonly AcademicPolicy $policy) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'class' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $scope = TeacherScope::for($request->user());

        $sessions = $scope->restrictStreams(AttendanceSession::query())
            ->when($filters['class'] ?? null, fn ($q, $id) => $q->where('school_class_id', $id))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('session_date', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('session_date', '<=', $d))
            ->with(['schoolClass:id,name', 'stream:id,name', 'taker:id,name'])
            ->withCount([
                'records',
                'records as attended_count' => fn ($q) => $q->whereIn('status', AttendanceStatus::attendedValues()),
            ])
            ->orderByDesc('session_date')->orderBy('school_class_id')
            ->paginate(25)->withQueryString();

        return Inertia::render('school/attendance/index', [
            'sessions' => PaginatedProps::from($sessions, fn (AttendanceSession $s) => [
                'id' => $s->public_id,
                'date' => $s->session_date->toDateString(),
                'class' => trim($s->schoolClass?->name.' '.($s->stream?->name ?? '')),
                'students' => $s->records_count,
                'attended' => $s->attended_count,
                'takenBy' => $s->taker?->name,
            ]),
            'filters' => ['class' => (string) ($filters['class'] ?? ''), 'from' => $filters['from'] ?? '', 'to' => $filters['to'] ?? ''],
            'classes' => $this->classOptions($scope),
            'today' => CarbonImmutable::today()->toDateString(),
            'trackingEnabled' => (bool) ($this->policy->attendanceSettings()['tracking_enabled'] ?? true),
        ]);
    }

    /** The register to take (or, when already taken, the recorded register). */
    public function register(Request $request): Response|RedirectResponse
    {
        $data = $request->validate(['class' => ['required', 'integer'], 'stream' => ['nullable', 'integer'], 'date' => ['required', 'date_format:Y-m-d']]);
        $class = SchoolClass::query()->findOrFail($data['class']);
        $stream = empty($data['stream']) ? null : ClassStream::query()->where('school_class_id', $class->getKey())->findOrFail($data['stream']);
        $date = CarbonImmutable::parse($data['date']);

        $register = $this->attendance->register($request->user(), $class, $stream, $date);

        if ($register['session'] !== null) {
            return redirect("/school/attendance/{$register['session']->public_id}");
        }

        return Inertia::render('school/attendance/register', $this->registerProps($request, $class, $stream, $date, $register) + [
            'problem' => $this->problem($date),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'school_class_id' => ['required', 'integer'],
            'class_stream_id' => ['nullable', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'marks' => ['required', 'array', 'max:500'],
            'marks.*.status' => ['required', 'string'],
            'marks.*.remarks' => ['nullable', 'string', 'max:255'],
        ]);
        $class = SchoolClass::query()->findOrFail($data['school_class_id']);
        $stream = empty($data['class_stream_id']) ? null : ClassStream::query()->where('school_class_id', $class->getKey())->findOrFail($data['class_stream_id']);

        $session = $this->attendance->record($request->user(), $class, $stream, $data['date'], $data['marks']);

        return redirect("/school/attendance/{$session->public_id}")->with('success', 'Attendance recorded.');
    }

    public function show(Request $request, AttendanceSession $session): Response
    {
        $session->load(['schoolClass', 'stream', 'taker:id,name', 'editor:id,name']);
        $register = $this->attendance->register($request->user(), $session->schoolClass, $session->stream, CarbonImmutable::parse($session->session_date));
        $corrections = AttendanceCorrection::query()
            ->whereIn('student_attendance_id', StudentAttendance::query()->where('attendance_session_id', $session->getKey())->select('id'))
            ->with(['corrector:id,name', 'record:id,student_id', 'record.student:id,first_name,middle_name,last_name'])
            ->latest('id')->get();

        return Inertia::render('school/attendance/show', $this->registerProps($request, $session->schoolClass, $session->stream, CarbonImmutable::parse($session->session_date), $register) + [
            'session' => [
                'id' => $session->public_id,
                'takenBy' => $session->taker?->name,
                'takenAt' => $session->taken_at?->toIso8601String(),
                'updatedBy' => $session->editor?->name,
            ],
            'corrections' => $corrections->map(fn (AttendanceCorrection $c) => [
                'student' => $c->record?->student?->full_name,
                'from' => $c->old_status->value,
                'to' => $c->new_status->value,
                'reason' => $c->reason,
                'by' => $c->corrector?->name,
                'at' => $c->created_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    public function update(Request $request, AttendanceSession $session): RedirectResponse
    {
        $data = $request->validate([
            'marks' => ['required', 'array', 'max:500'],
            'marks.*.status' => ['required', 'string'],
            'marks.*.remarks' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $changed = $this->attendance->correct($request->user(), $session, $data['marks'], $data['reason']);

        return back()->with('success', $changed === 0 ? 'Nothing changed.' : "{$changed} ".str('mark')->plural($changed).' corrected.');
    }

    /** A student's attendance: per term summaries and the latest marks. */
    public function student(Request $request, Student $student, AttendanceSummary $summary): Response
    {
        $enrolment = StudentEnrolment::query()->where('student_id', $student->getKey())->orderByDesc('enrolled_on')->first();
        $scope = TeacherScope::for($request->user());

        if (! $scope->all() && ($enrolment === null || ! $scope->covers((int) $enrolment->school_class_id, $enrolment->class_stream_id ? (int) $enrolment->class_stream_id : null, null, true))) {
            throw new AuthorizationException('You can only see the attendance of students in classes you teach.');
        }

        $records = StudentAttendance::query()->where('student_id', $student->getKey())
            ->join('attendance_sessions', 'attendance_sessions.id', '=', 'student_attendance.attendance_session_id')
            ->leftJoin('school_classes', 'school_classes.id', '=', 'attendance_sessions.school_class_id')
            ->orderByDesc('attendance_sessions.session_date')
            ->select(['student_attendance.id', 'student_attendance.status', 'student_attendance.remarks', 'attendance_sessions.session_date', 'attendance_sessions.public_id as session_id', 'attendance_sessions.academic_term_id', 'school_classes.name as class_name'])
            ->paginate(30)->withQueryString();

        $terms = AcademicTerm::query()->whereIn('id', StudentAttendance::query()->where('student_id', $student->getKey())
            ->join('attendance_sessions', 'attendance_sessions.id', '=', 'student_attendance.attendance_session_id')->select('attendance_sessions.academic_term_id'))
            ->with('academicYear:id,name')->orderByDesc('start_date')->get();

        return Inertia::render('school/attendance/student', [
            'student' => ['id' => $student->public_id, 'name' => $student->full_name, 'admissionNumber' => $student->admission_number],
            'terms' => $terms->map(fn (AcademicTerm $t) => [
                'term' => $t->name.' · '.$t->academicYear?->name,
            ] + $summary->student((int) $student->getKey(), null, null, (int) $t->getKey()))->values()->all(),
            'overall' => $summary->student((int) $student->getKey()),
            'records' => PaginatedProps::from($records, fn ($r) => [
                'date' => CarbonImmutable::parse($r->session_date)->toDateString(),
                'status' => $r->status->value,
                'remarks' => $r->remarks,
                'class' => $r->class_name,
                'session' => $r->session_id,
            ]),
        ]);
    }

    /**
     * @param  array{term: AcademicTerm, session: AttendanceSession|null, students: Collection}  $register
     * @return array<string, mixed>
     */
    private function registerProps(Request $request, SchoolClass $class, ?ClassStream $stream, CarbonImmutable $date, array $register): array
    {
        $user = $request->user();

        return [
            'register' => [
                'class' => ['id' => (string) $class->getKey(), 'name' => $class->name],
                'stream' => $stream ? ['id' => (string) $stream->getKey(), 'name' => $stream->name] : null,
                'date' => $date->toDateString(),
                'dateLabel' => $date->format('l j F Y'),
                'term' => $register['term']->name,
            ],
            'students' => $register['students']->map(fn (array $row) => [
                'id' => (string) $row['student']->getKey(),
                'publicId' => $row['student']->public_id,
                'name' => $row['student']->full_name,
                'admissionNumber' => $row['student']->admission_number,
                'status' => $row['record']?->status->value,
                'remarks' => $row['record']?->remarks,
            ])->values()->all(),
            'statuses' => array_map(fn (string $s) => ['value' => $s, 'label' => AttendanceStatus::from($s)->label()], $this->policy->attendanceStatuses()),
            'can' => [
                'record' => $this->attendance->canRecordFor($user, $class, $stream),
                'correct' => $this->attendance->canCorrectFor($user, $class, $stream),
                'history' => $user->hasPermissionTo(Permission::AttendanceView->value),
            ],
        ];
    }

    /** Why the register cannot be taken on this date (shown before anyone marks a student), if at all. */
    private function problem(CarbonImmutable $date): ?string
    {
        try {
            $this->attendance->assertSchoolDay($date);
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first();
        }

        return null;
    }
}
