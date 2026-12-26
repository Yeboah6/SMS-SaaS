<?php

namespace App\Services\Attendance;

use App\Enums\Academic\AttendanceStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\CalendarEvent;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Attendance\AttendanceCorrection;
use App\Models\Attendance\AttendanceSession;
use App\Models\Attendance\StudentAttendance;
use App\Models\People\Student;
use App\Models\People\StudentClassAssignment;
use App\Models\User;
use App\Services\Academic\AcademicPolicy;
use App\Services\Academic\TeacherScope;
use App\Services\Audit\AuditLogger;
use App\Services\Communication\FamilyMessages;
use App\Services\Configuration\SchoolConfigurationService;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Class registers. A register is a class (or one of its streams) on one school day, inside a term of the school's
 * calendar. The students on it are those whose class assignment covered that day, so a register is right even for a
 * past date or after a student changed class. Recording creates the register and every mark in one transaction;
 * any later change is a correction that needs attendance.correct and a reason, and is kept with the old value.
 */
class StudentAttendanceService
{
    use AuthorizesActions;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AcademicPolicy $policy,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Everything a register page needs: the term, the expected students (with their marks if already recorded).
     *
     * @return array{term: AcademicTerm, session: AttendanceSession|null, students: Collection<int, array{student: Student, enrolment_id: int, record: StudentAttendance|null}>}
     */
    public function register(User $actor, SchoolClass $class, ?ClassStream $stream, CarbonImmutable $date): array
    {
        $this->authorizeView($actor, $class, $stream);
        $this->assertStream($class, $stream);
        $term = $this->termFor($date);

        $session = AttendanceSession::query()->where('school_class_id', $class->getKey())
            ->where('class_stream_id', $stream?->getKey())->where('session_date', $date->toDateString())->first();
        $records = $session ? StudentAttendance::query()->where('attendance_session_id', $session->getKey())->get()->keyBy('student_id') : collect();

        $students = $this->expected($class, $stream, $date, $term)->map(fn (array $row) => $row + ['record' => $records[$row['student']->getKey()] ?? null]);

        // Students marked on the register who are no longer expected (their class history was corrected) stay visible.
        foreach ($records->except($students->map(fn ($row) => $row['student']->getKey())->all()) as $record) {
            $students->push(['student' => $record->student, 'enrolment_id' => (int) $record->student_enrolment_id, 'record' => $record]);
        }

        return ['term' => $term, 'session' => $session, 'students' => $students->values()];
    }

    /**
     * Records a register: every expected student gets a mark.
     *
     * @param  array<int|string, array{status: string, remarks?: string|null}>  $marks  keyed by student id
     */
    public function record(User $actor, SchoolClass $class, ?ClassStream $stream, string $date, array $marks): AttendanceSession
    {
        $this->authorize($actor, Permission::AttendanceRecord, 'You do not have permission to take attendance.');
        $this->assertCovers($actor, $class, $stream);
        $this->assertStream($class, $stream);

        $day = CarbonImmutable::parse($date)->startOfDay();
        $this->assertSchoolDay($day);
        $term = $this->termFor($day);
        $expected = $this->expected($class, $stream, $day, $term)->keyBy(fn ($row) => $row['student']->getKey());

        if ($expected->isEmpty()) {
            throw ValidationException::withMessages(['marks' => 'No students were in this class on that day.']);
        }

        $this->assertMarks($marks, $expected);

        try {
            $session = DB::transaction(function () use ($actor, $class, $stream, $day, $term, $marks, $expected) {
                $session = (new AttendanceSession)->forceFill([
                    'academic_year_id' => $term->academic_year_id,
                    'academic_term_id' => $term->getKey(),
                    'school_class_id' => $class->getKey(),
                    'class_stream_id' => $stream?->getKey(),
                    'session_date' => $day->toDateString(),
                    'taken_by' => $actor->getKey(),
                    'taken_at' => now(),
                ]);
                $session->save();

                $now = now();
                $rows = $expected->map(fn (array $row, int $id) => [
                    'school_id' => $this->context->idOrFail(),
                    'attendance_session_id' => $session->getKey(),
                    'student_id' => $id,
                    'student_enrolment_id' => $row['enrolment_id'],
                    'status' => $marks[$id]['status'],
                    'remarks' => $this->remarks($marks[$id]['remarks'] ?? null),
                    'recorded_by' => $actor->getKey(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all();

                foreach (array_chunk($rows, 200) as $chunk) {
                    StudentAttendance::query()->insert($chunk);
                }

                return $session;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['marks' => 'Attendance for this register has already been recorded. Open it to make a correction.']);
        }

        $this->audit->record('attendance.recorded', $session, [
            'class' => $class->name,
            'stream' => $stream?->name,
            'date' => $day->toDateString(),
            'counts' => collect($marks)->countBy('status')->all(),
        ], actor: $actor);

        // Phase 12: absence alerts to guardians, when the school has them switched on.
        $messages = app(FamilyMessages::class);
        $messages->afterCommit(fn () => $messages->absences($session));

        return $session;
    }

    /**
     * Corrects marks of a recorded register. Each changed status is kept (old and new, reason, who) in
     * attendance_corrections. Expected students missing from the register (admitted after it was taken) can be added.
     *
     * @param  array<int|string, array{status: string, remarks?: string|null}>  $changes  keyed by student id
     */
    public function correct(User $actor, AttendanceSession $session, array $changes, string $reason): int
    {
        $this->authorize($actor, Permission::AttendanceCorrect, 'You do not have permission to correct attendance.');
        $session->loadMissing(['schoolClass', 'stream', 'term']);
        $this->assertCovers($actor, $session->schoolClass, $session->stream);

        if (mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => 'Give a reason for the correction (at least 5 characters).']);
        }

        $offered = $this->policy->attendanceStatuses();
        $expected = $this->expected($session->schoolClass, $session->stream, CarbonImmutable::parse($session->session_date), $session->term)
            ->keyBy(fn ($row) => $row['student']->getKey());

        $changed = DB::transaction(function () use ($actor, $session, $changes, $reason, $offered, $expected) {
            $records = StudentAttendance::query()->where('attendance_session_id', $session->getKey())->lockForUpdate()->get()->keyBy('student_id');
            $changed = 0;

            foreach ($changes as $studentId => $change) {
                $studentId = (int) $studentId;
                $status = AttendanceStatus::tryFrom((string) ($change['status'] ?? ''));

                if ($status === null || ! in_array($status->value, $offered, true)) {
                    throw ValidationException::withMessages(["marks.{$studentId}.status" => 'Choose one of the school\'s attendance statuses.']);
                }

                $remarks = $this->remarks($change['remarks'] ?? null);
                $record = $records[$studentId] ?? null;

                if ($record === null) {
                    if (! $expected->has($studentId)) {
                        throw ValidationException::withMessages(["marks.{$studentId}.status" => 'This student was not in the class on that day.']);
                    }

                    $record = (new StudentAttendance)->forceFill([
                        'attendance_session_id' => $session->getKey(),
                        'student_id' => $studentId,
                        'student_enrolment_id' => $expected[$studentId]['enrolment_id'],
                        'status' => $status,
                        'remarks' => $remarks,
                        'recorded_by' => $actor->getKey(),
                    ]);
                    $record->save();
                    $changed++;

                    continue;
                }

                if ($record->status === $status && $record->remarks === $remarks) {
                    continue;
                }

                if ($record->status !== $status) {
                    (new AttendanceCorrection)->forceFill([
                        'student_attendance_id' => $record->getKey(),
                        'old_status' => $record->status,
                        'new_status' => $status,
                        'reason' => trim($reason),
                        'corrected_by' => $actor->getKey(),
                    ])->save();
                }

                $record->forceFill(['status' => $status, 'remarks' => $remarks, 'updated_by' => $actor->getKey()])->save();
                $changed++;
            }

            if ($changed > 0) {
                $session->forceFill(['updated_by' => $actor->getKey()])->save();
            }

            return $changed;
        });

        if ($changed > 0) {
            $this->audit->record('attendance.corrected', $session, [
                'class' => $session->schoolClass->name,
                'stream' => $session->stream?->name,
                'date' => CarbonImmutable::parse($session->session_date)->toDateString(),
                'changed' => $changed,
                'reason' => trim($reason),
            ], actor: $actor);
        }

        return $changed;
    }

    /** The term containing the date. Attendance is only taken inside a term. */
    public function termFor(CarbonImmutable $date): AcademicTerm
    {
        $term = AcademicTerm::query()->where('start_date', '<=', $date->toDateString())->where('end_date', '>=', $date->toDateString())->first();

        if ($term === null) {
            throw ValidationException::withMessages(['date' => $date->format('j M Y').' is not in any term of the school\'s academic calendar.']);
        }

        return $term;
    }

    /**
     * Students whose class assignment (and enrolment in the term's year) covered the date.
     *
     * @return Collection<int, array{student: Student, enrolment_id: int}>
     */
    public function expected(SchoolClass $class, ?ClassStream $stream, CarbonImmutable $date, AcademicTerm $term): Collection
    {
        $day = $date->toDateString();

        $assignments = StudentClassAssignment::query()
            ->join('student_enrolments', 'student_enrolments.id', '=', 'student_class_assignments.student_enrolment_id')
            ->where('student_class_assignments.school_class_id', $class->getKey())
            ->when($stream !== null, fn ($q) => $q->where('student_class_assignments.class_stream_id', $stream->getKey()))
            ->where('student_class_assignments.effective_from', '<=', $day)
            // An assignment closed on day D ended that morning: on D the student is in their new class only.
            ->where(fn ($q) => $q->whereNull('student_class_assignments.effective_to')->orWhere('student_class_assignments.effective_to', '>', $day))
            ->where('student_enrolments.academic_year_id', $term->academic_year_id)
            ->get(['student_enrolments.student_id', 'student_enrolments.id as enrolment_id']);

        $students = Student::query()->whereKey($assignments->pluck('student_id')->unique())->get()->keyBy('id');

        return $assignments->unique('student_id')
            ->filter(fn ($row) => $students->has($row->student_id))
            ->map(fn ($row) => ['student' => $students[$row->student_id], 'enrolment_id' => (int) $row->enrolment_id])
            ->sortBy(fn ($row) => mb_strtolower($row['student']->last_name.' '.$row['student']->first_name))
            ->values();
    }

    public function canRecordFor(User $actor, SchoolClass $class, ?ClassStream $stream): bool
    {
        return $this->allows($actor, Permission::AttendanceRecord) && TeacherScope::for($actor)->covers($class->getKey(), $stream?->getKey());
    }

    public function canCorrectFor(User $actor, SchoolClass $class, ?ClassStream $stream): bool
    {
        return $this->allows($actor, Permission::AttendanceCorrect) && TeacherScope::for($actor)->covers($class->getKey(), $stream?->getKey());
    }

    /** Weekday from Settings → Attendance, not a closure in the school calendar, and not in the future. */
    public function assertSchoolDay(CarbonImmutable $day): void
    {
        $settings = $this->policy->attendanceSettings();

        if (! ($settings['tracking_enabled'] ?? true)) {
            throw ValidationException::withMessages(['date' => 'Attendance tracking is turned off in Settings → Attendance.']);
        }

        if ($day->isAfter(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['date' => 'Attendance cannot be recorded for a future date.']);
        }

        $weekday = SchoolConfigurationService::WEEKDAYS[$day->dayOfWeekIso - 1];

        if (! in_array($weekday, (array) ($settings['days'] ?? []), true)) {
            throw ValidationException::withMessages(['date' => $day->format('l').' is not a school day (Settings → Attendance).']);
        }

        $closure = CalendarEvent::query()->where('is_school_closed', true)->overlapping($day->toDateString(), $day->toDateString())->first();

        if ($closure !== null) {
            throw ValidationException::withMessages(['date' => "The school is closed on {$day->format('j M Y')} ({$closure->title})."]);
        }
    }

    private function authorizeView(User $actor, SchoolClass $class, ?ClassStream $stream): void
    {
        $this->authorize($actor, Permission::AttendanceView, 'You do not have permission to view attendance.');

        if (! TeacherScope::for($actor)->covers($class->getKey(), $stream?->getKey(), anyStream: true)) {
            throw new AuthorizationException('You can only see the attendance of classes you teach.');
        }
    }

    private function assertCovers(User $actor, SchoolClass $class, ?ClassStream $stream): void
    {
        if (! TeacherScope::for($actor)->covers($class->getKey(), $stream?->getKey())) {
            throw new AuthorizationException('You can only take attendance for classes you teach.');
        }
    }

    /** A class divided into streams keeps one register per stream, so no student is ever on two registers of a day. */
    private function assertStream(SchoolClass $class, ?ClassStream $stream): void
    {
        if ($stream !== null && (int) $stream->school_class_id !== (int) $class->getKey()) {
            throw ValidationException::withMessages(['class_stream_id' => "Choose a stream of {$class->name}."]);
        }

        if ($stream === null && ClassStream::query()->where('school_class_id', $class->getKey())->where('status', RecordStatus::Active->value)->exists()) {
            throw ValidationException::withMessages(['class_stream_id' => "{$class->name} is divided into streams: take attendance for each stream."]);
        }
    }

    /**
     * @param  array<int|string, mixed>  $marks
     * @param  Collection<int, array{student: Student, enrolment_id: int}>  $expected
     */
    private function assertMarks(array $marks, Collection $expected): void
    {
        $offered = $this->policy->attendanceStatuses();
        $errors = [];

        foreach ($marks as $id => $mark) {
            if (! $expected->has((int) $id)) {
                $errors["marks.{$id}.status"] = 'This student was not in the class on that day.';
            } elseif (! in_array((string) ($mark['status'] ?? ''), $offered, true)) {
                $errors["marks.{$id}.status"] = 'Choose one of the school\'s attendance statuses.';
            }
        }

        foreach ($expected as $id => $row) {
            if (! isset($marks[$id])) {
                $errors["marks.{$id}.status"] = "Mark {$row['student']->first_name} {$row['student']->last_name}.";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function remarks(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === '' || $value === null ? null : mb_substr($value, 0, 255);
    }
}
