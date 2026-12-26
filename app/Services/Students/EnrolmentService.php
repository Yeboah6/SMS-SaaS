<?php

namespace App\Services\Students;

use App\Enums\AcademicStatus;
use App\Enums\People\EnrolmentStatus;
use App\Enums\People\RecordStatus;
use App\Enums\People\StudentStatus;
use App\Enums\Permission;
use App\Exceptions\Subscriptions\CapacityExceededException;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\People\Student;
use App\Models\People\StudentClassAssignment;
use App\Models\People\StudentEnrolment;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Communication\FamilyMessages;
use App\Services\People\AuthorizesActions;
use App\Services\Subscriptions\CapacityService;
use App\Services\Tenancy\SchoolContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of enrolments. Every operation that makes a student count against the school's capacity (admission,
 * re-enrolment) runs under a lock on the school row, so concurrent requests are serialised and the active count read
 * inside the lock is exact: two requests can never both take the last place.
 */
class EnrolmentService
{
    use AuthorizesActions;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly CapacityService $capacity,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Runs $callback in a transaction holding the school's row lock. The lock must be the first statement of the
     * transaction: InnoDB takes its read snapshot at the first plain read, so taking the lock first guarantees the
     * capacity count sees every enrolment committed before the lock was granted.
     *
     * @template T
     *
     * @param  Closure(School): T  $callback
     * @return T
     */
    public function underSchoolLock(Closure $callback): mixed
    {
        $schoolId = $this->context->idOrFail();

        $result = DB::transaction(function () use ($schoolId, $callback) {
            $school = School::query()->whereKey($schoolId)->lockForUpdate()->firstOrFail();

            return $callback($school);
        });

        $this->capacity->checkThresholds($this->context->schoolOrFail());

        return $result;
    }

    /**
     * Admits an applicant, or re-enrols a student who left (transferred, withdrew, graduated or became inactive).
     * The new enrolment is active and counts against capacity immediately.
     *
     * @param  array{academic_year_id: int, school_class_id: int, class_stream_id?: int|null, enrolled_on?: string|null, reason?: string|null}  $placement
     */
    public function enrol(User $actor, Student $student, array $placement): StudentEnrolment
    {
        $returning = $student->status !== StudentStatus::Applicant;
        $this->authorize($actor, $returning ? Permission::StudentsManageEnrolments : Permission::StudentsAdmit);

        return $this->underSchoolLock(fn (School $school) => $this->enrolLocked($actor, $school, $student, $placement));
    }

    /**
     * Enrolment inside underSchoolLock(). Callers that create the student in the same transaction (admission form,
     * import) use this directly so the student and the enrolment commit together.
     *
     * @param  array{academic_year_id: int, school_class_id: int, class_stream_id?: int|null, enrolled_on?: string|null, reason?: string|null}  $placement
     */
    public function enrolLocked(User $actor, School $school, Student $student, array $placement): StudentEnrolment
    {
        $student = Student::query()->whereKey($student->getKey())->lockForUpdate()->firstOrFail();
        $returning = $student->status !== StudentStatus::Applicant;

        if ($student->status->isEnrolled()) {
            throw ValidationException::withMessages(['student' => "{$student->full_name} is already enrolled."]);
        }

        [$year, $class, $stream] = $this->placement($placement);
        $enrolledOn = $this->date($placement['enrolled_on'] ?? null, 'enrolled_on');

        if ($enrolledOn->gt($year->end_date)) {
            throw ValidationException::withMessages(['enrolled_on' => 'The enrolment date cannot be after the end of the academic year.']);
        }

        $this->assertCapacity($school);
        $this->assertClassHasRoom($year, $class, $stream);

        try {
            $enrolment = (new StudentEnrolment)->forceFill([
                'student_id' => $student->getKey(),
                'academic_year_id' => $year->getKey(),
                'school_class_id' => $class->getKey(),
                'class_stream_id' => $stream?->getKey(),
                'status' => EnrolmentStatus::Active,
                'enrolled_on' => $enrolledOn,
                'created_by' => $actor->getKey(),
            ]);
            $enrolment->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['student' => "{$student->full_name} is already enrolled."]);
        }

        $this->openAssignment($actor, $enrolment, $class, $stream, $enrolledOn, $returning ? 'Re-enrolment' : 'Admission');

        $previous = $student->status;
        $student->forceFill([
            'status' => StudentStatus::Active,
            'status_changed_at' => now(),
            'admission_date' => $student->admission_date ?? $enrolledOn,
            'admission_academic_year_id' => $student->admission_academic_year_id ?? $year->getKey(),
        ])->save();

        $this->audit->record($returning ? 'students.re_enrolled' : 'students.admitted', $student, [
            'admission_number' => $student->admission_number,
            'from_status' => $previous->value,
            'academic_year' => $year->name,
            'class' => $class->name,
            'stream' => $stream?->name,
            'enrolled_on' => $enrolledOn->toDateString(),
            'reason' => $placement['reason'] ?? null,
        ], actor: $actor);

        // Phase 12: a notice to guardians who already use the parent portal (for example for a sibling).
        if (! $returning) {
            $messages = app(FamilyMessages::class);
            $messages->afterCommit(fn () => $messages->admitted($student, $enrolment));
        }

        return $enrolment;
    }

    /**
     * Moves an active enrolment to another class or stream. The enrolment (and the capacity it uses) is unchanged;
     * the previous assignment is closed and kept as history.
     */
    public function changeClass(User $actor, StudentEnrolment $enrolment, int $classId, ?int $streamId, ?string $effective, ?string $reason): StudentEnrolment
    {
        $this->authorize($actor, Permission::StudentsManageEnrolments);

        return DB::transaction(function () use ($actor, $enrolment, $classId, $streamId, $effective, $reason) {
            $enrolment = StudentEnrolment::query()->whereKey($enrolment->getKey())->lockForUpdate()->firstOrFail();

            if ($enrolment->status !== EnrolmentStatus::Active) {
                throw ValidationException::withMessages(['school_class_id' => 'Only an active enrolment can change class.']);
            }

            [, $class, $stream] = $this->placement(['academic_year_id' => $enrolment->academic_year_id, 'school_class_id' => $classId, 'class_stream_id' => $streamId], allowClosedYear: true);

            if ($class->getKey() === $enrolment->school_class_id && $stream?->getKey() === $enrolment->class_stream_id) {
                throw ValidationException::withMessages(['school_class_id' => 'The student is already in this class and stream.']);
            }

            $date = $this->date($effective, 'effective_from');
            $current = $enrolment->assignments()->whereNull('effective_to')->lockForUpdate()->first();

            if ($date->lt($enrolment->enrolled_on) || ($current && $date->lt($current->effective_from))) {
                throw ValidationException::withMessages(['effective_from' => 'The change cannot take effect before the current class assignment started.']);
            }

            $this->assertClassHasRoom($enrolment->academicYear, $class, $stream, $enrolment);

            $from = ['class' => $enrolment->schoolClass->name, 'stream' => $enrolment->stream?->name];
            $current?->forceFill(['effective_to' => $date])->save();
            $this->openAssignment($actor, $enrolment, $class, $stream, $date, $reason);
            $enrolment->forceFill(['school_class_id' => $class->getKey(), 'class_stream_id' => $stream?->getKey()])->save();

            $this->audit->record('students.class_changed', $enrolment->student, [
                'from' => $from,
                'to' => ['class' => $class->name, 'stream' => $stream?->name],
                'effective_from' => $date->toDateString(),
                'reason' => $reason,
            ], actor: $actor);

            return $enrolment->refresh();
        });
    }

    /** Ends the student's active enrolment (if any) when they leave. History is kept; the place is freed. */
    public function endActive(User $actor, Student $student, EnrolmentStatus $status, CarbonImmutable $on, ?string $reason): ?StudentEnrolment
    {
        $enrolment = StudentEnrolment::query()->where('student_id', $student->getKey())->active()->lockForUpdate()->first();

        if ($enrolment === null) {
            return null;
        }

        $ended = $on->lt($enrolment->enrolled_on) ? CarbonImmutable::parse($enrolment->enrolled_on) : $on;

        $enrolment->assignments()->whereNull('effective_to')->update(['effective_to' => $ended->toDateString(), 'updated_at' => now()]);
        $enrolment->forceFill([
            'status' => $status,
            'ended_on' => $ended,
            'end_reason' => $reason,
            'ended_by' => $actor->getKey(),
        ])->save();

        return $enrolment;
    }

    /**
     * Year-end progression, inside underSchoolLock(): completes the student's enrolment of the year that is ending and
     * opens an active enrolment in the next year, in the next class (promotion) or the same class (repeating). The
     * number of active students does not change, so no subscription capacity is used; class and stream sizes still
     * apply. The new enrolment starts on the first day of the new year, which may still be ahead.
     */
    public function progressLocked(User $actor, StudentEnrolment $from, AcademicYear $toYear, SchoolClass $class, ?ClassStream $stream, string $reason): StudentEnrolment
    {
        $from = StudentEnrolment::query()->whereKey($from->getKey())->lockForUpdate()->firstOrFail();

        if ($from->status !== EnrolmentStatus::Active) {
            throw ValidationException::withMessages(['student' => 'The enrolment has already ended.']);
        }

        [, $class, $stream] = $this->placement(['academic_year_id' => $toYear->getKey(), 'school_class_id' => $class->getKey(), 'class_stream_id' => $stream?->getKey()]);
        $endedOn = $this->completeLocked($actor, $from, $reason);
        $startsOn = $endedOn->gt($toYear->start_date) ? $endedOn : CarbonImmutable::parse($toYear->start_date);

        $this->assertClassHasRoom($toYear, $class, $stream);

        try {
            $enrolment = (new StudentEnrolment)->forceFill([
                'student_id' => $from->student_id,
                'academic_year_id' => $toYear->getKey(),
                'school_class_id' => $class->getKey(),
                'class_stream_id' => $stream?->getKey(),
                'status' => EnrolmentStatus::Active,
                'enrolled_on' => $startsOn,
                'created_by' => $actor->getKey(),
            ]);
            $enrolment->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['student' => 'The student already has an active enrolment.']);
        }

        $this->openAssignment($actor, $enrolment, $class, $stream, $startsOn, $reason);

        return $enrolment;
    }

    /** Completes the enrolment of a student who finishes their final class, and marks the student as graduated. */
    public function graduateLocked(User $actor, StudentEnrolment $from, string $reason): void
    {
        $from = StudentEnrolment::query()->whereKey($from->getKey())->lockForUpdate()->firstOrFail();

        if ($from->status !== EnrolmentStatus::Active) {
            throw ValidationException::withMessages(['student' => 'The enrolment has already ended.']);
        }

        $this->completeLocked($actor, $from, $reason);
        Student::query()->whereKey($from->student_id)->lockForUpdate()->firstOrFail()
            ->forceFill(['status' => StudentStatus::Graduated, 'status_changed_at' => now()])->save();
    }

    /** Ends an active enrolment as completed: today, or the last day of its year if that has passed. */
    private function completeLocked(User $actor, StudentEnrolment $enrolment, string $reason): CarbonImmutable
    {
        $yearEnd = CarbonImmutable::parse(AcademicYear::query()->whereKey($enrolment->academic_year_id)->value('end_date'));
        $ended = CarbonImmutable::today()->gt($yearEnd) ? $yearEnd : CarbonImmutable::today();
        $ended = $ended->lt($enrolment->enrolled_on) ? CarbonImmutable::parse($enrolment->enrolled_on) : $ended;

        $enrolment->assignments()->whereNull('effective_to')->update(['effective_to' => $ended->toDateString(), 'updated_at' => now()]);
        $enrolment->forceFill([
            'status' => EnrolmentStatus::Completed,
            'ended_on' => $ended,
            'end_reason' => $reason,
            'ended_by' => $actor->getKey(),
        ])->save();

        return $ended;
    }

    /** Throws a validation error that says why the school cannot take another student. */
    public function assertCapacity(School $school, int $count = 1): void
    {
        try {
            $this->capacity->assertCanEnrol($school, $count);
        } catch (CapacityExceededException $e) {
            throw ValidationException::withMessages(['capacity' => self::capacityMessage($e->permitted, $e->active, $count)]);
        }
    }

    public static function capacityMessage(?int $permitted, ?int $active, int $count = 1): string
    {
        if ($permitted === null) {
            return 'Students cannot be enrolled because the school does not have an active subscription. Renew or choose a plan in Subscription.';
        }

        $places = max(0, $permitted - (int) $active);

        return $count === 1
            ? "The school has reached its permitted capacity of {$permitted} active students. Purchase additional capacity or upgrade the plan in Subscription."
            : "Only {$places} of the {$count} students can be enrolled: the school's permitted capacity is {$permitted} active students and {$active} are enrolled. Purchase additional capacity or upgrade the plan in Subscription.";
    }

    /**
     * Resolves and checks a placement. Ids come from the request but are looked up through the school-scoped models,
     * so another school's year, class or stream is simply not found.
     *
     * @param  array{academic_year_id: int, school_class_id: int, class_stream_id?: int|null}  $placement
     * @return array{0: AcademicYear, 1: SchoolClass, 2: ClassStream|null}
     */
    public function placement(array $placement, bool $allowClosedYear = false): array
    {
        $year = AcademicYear::query()->find($placement['academic_year_id'] ?? null);
        $class = SchoolClass::query()->find($placement['school_class_id'] ?? null);
        $streamId = $placement['class_stream_id'] ?? null;
        $stream = $streamId ? ClassStream::query()->where('school_class_id', $class?->getKey())->find($streamId) : null;

        $errors = array_filter([
            'academic_year_id' => match (true) {
                $year === null => 'Choose an academic year.',
                ! $allowClosedYear && $year->status === AcademicStatus::Closed => 'Students cannot be enrolled in a closed academic year.',
                default => null,
            },
            'school_class_id' => match (true) {
                $class === null => 'Choose a class.',
                $class->status !== RecordStatus::Active => 'This class is inactive.',
                default => null,
            },
            'class_stream_id' => match (true) {
                $class !== null && $streamId && $stream === null => 'Choose a stream of the selected class.',
                $stream !== null && $stream->status !== RecordStatus::Active => 'This stream is inactive.',
                $class !== null && ! $streamId && $class->streams()->active()->exists() => 'Choose a stream: this class is divided into streams.',
                default => null,
            },
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$year, $class, $stream];
    }

    /** Optional class and stream capacities (room sizes), separate from the subscription capacity. */
    private function assertClassHasRoom(AcademicYear $year, SchoolClass $class, ?ClassStream $stream, ?StudentEnrolment $except = null): void
    {
        $count = fn (string $column, int $id) => StudentEnrolment::query()->active()->where('academic_year_id', $year->getKey())
            ->where($column, $id)->when($except, fn ($q) => $q->whereKeyNot($except->getKey()))->count();

        if ($class->capacity !== null && $count('school_class_id', $class->getKey()) >= $class->capacity) {
            throw ValidationException::withMessages(['school_class_id' => "{$class->name} is full ({$class->capacity} students)."]);
        }

        if ($stream?->capacity !== null && $count('class_stream_id', $stream->getKey()) >= $stream->capacity) {
            throw ValidationException::withMessages(['class_stream_id' => "{$class->name} {$stream->name} is full ({$stream->capacity} students)."]);
        }
    }

    private function openAssignment(User $actor, StudentEnrolment $enrolment, SchoolClass $class, ?ClassStream $stream, CarbonImmutable $from, ?string $reason): void
    {
        (new StudentClassAssignment)->forceFill([
            'student_enrolment_id' => $enrolment->getKey(),
            'school_class_id' => $class->getKey(),
            'class_stream_id' => $stream?->getKey(),
            'effective_from' => $from,
            'reason' => $reason,
            'changed_by' => $actor->getKey(),
        ])->save();
    }

    private function date(?string $value, string $field): CarbonImmutable
    {
        $date = $value ? CarbonImmutable::parse($value)->startOfDay() : CarbonImmutable::today();

        if ($date->isFuture()) {
            throw ValidationException::withMessages([$field => 'The date cannot be in the future.']);
        }

        return $date;
    }
}
