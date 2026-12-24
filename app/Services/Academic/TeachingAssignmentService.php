<?php

namespace App\Services\Academic;

use App\Enums\People\EmploymentStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Academic\TeachingAssignment;
use App\Models\People\StaffMember;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who teaches which class, stream and subject. The only writer of teaching assignments. Ending an assignment keeps it
 * as history; reassigning ends the old one and opens a new one in the same transaction. Each change locks the class
 * row, so two people cannot give the same subject to two teachers at the same time when the school does not allow it.
 *
 * Uses the existing teacher records: a teacher's internal identity and staff number are never touched here.
 */
class TeachingAssignmentService
{
    use AuthorizesActions;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AcademicPolicy $policy,
        private readonly AuditLogger $audit,
    ) {}

    public function assign(User $actor, StaffMember $staff, SchoolClass $class, ?ClassStream $stream = null, ?Subject $subject = null, ?string $startsOn = null): TeachingAssignment
    {
        $this->authorize($actor, Permission::TeachingAssignmentsManage, 'You do not have permission to manage teaching assignments.');
        $this->context->schoolOrFail();

        $assignment = DB::transaction(function () use ($actor, $staff, $class, $stream, $subject, $startsOn) {
            SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->firstOrFail();
            $this->validate($staff, $class, $stream, $subject);

            return $this->open($actor, $staff, $class, $stream, $subject, $startsOn);
        });

        $this->audit->record('teachers.assignment_added', $staff, $this->describe($assignment), actor: $actor);

        return $assignment;
    }

    /** Gives an assignment to another teacher: the current one is ended (kept as history) and a new one opened. */
    public function reassign(User $actor, TeachingAssignment $assignment, StaffMember $to, ?string $reason = null): TeachingAssignment
    {
        $this->authorize($actor, Permission::TeachingAssignmentsManage, 'You do not have permission to manage teaching assignments.');

        $new = DB::transaction(function () use ($actor, $assignment, $to, $reason) {
            SchoolClass::query()->whereKey($assignment->school_class_id)->lockForUpdate()->firstOrFail();
            $current = TeachingAssignment::query()->whereKey($assignment->getKey())->lockForUpdate()->firstOrFail();

            if (! $current->isOpen()) {
                throw ValidationException::withMessages(['staff_member_id' => 'This assignment has already ended.']);
            }

            if ((int) $current->staff_member_id === (int) $to->getKey()) {
                throw ValidationException::withMessages(['staff_member_id' => 'Choose a different teacher.']);
            }

            $from = $current->staffMember;
            $this->close($actor, $current, $reason ?: 'Reassigned to '.$to->full_name);
            $this->validate($to, $current->schoolClass, $current->stream, $current->subject);
            $new = $this->open($actor, $to, $current->schoolClass, $current->stream, $current->subject, null);

            $this->audit->record('teachers.assignment_reassigned', $to, ['from' => $from?->full_name, 'to' => $to->full_name, 'reason' => $reason] + $this->describe($new), actor: $actor);

            return $new;
        });

        return $new;
    }

    public function end(User $actor, TeachingAssignment $assignment, ?string $reason = null): void
    {
        $this->authorize($actor, Permission::TeachingAssignmentsManage, 'You do not have permission to manage teaching assignments.');

        DB::transaction(function () use ($actor, $assignment, $reason) {
            $current = TeachingAssignment::query()->whereKey($assignment->getKey())->lockForUpdate()->firstOrFail();

            if (! $current->isOpen()) {
                throw ValidationException::withMessages(['assignment' => 'This assignment has already ended.']);
            }

            $this->close($actor, $current, $reason);
            $this->audit->record('teachers.assignment_removed', $current->staffMember, $this->describe($current) + ['reason' => $reason], actor: $actor);
        });
    }

    private function validate(StaffMember $staff, SchoolClass $class, ?ClassStream $stream, ?Subject $subject): void
    {
        if (! $staff->isTeacher() || $staff->employment_status !== EmploymentStatus::Active) {
            throw ValidationException::withMessages(['staff_member_id' => 'Choose an active teacher of this school.']);
        }

        if ($class->status !== RecordStatus::Active) {
            throw ValidationException::withMessages(['school_class_id' => "{$class->name} is inactive."]);
        }

        if ($stream !== null && ((int) $stream->school_class_id !== (int) $class->getKey() || $stream->status !== RecordStatus::Active)) {
            throw ValidationException::withMessages(['class_stream_id' => "Choose an active stream of {$class->name}."]);
        }

        if ($subject !== null) {
            if ($subject->status !== RecordStatus::Active) {
                throw ValidationException::withMessages(['subject_id' => "{$subject->name} is inactive."]);
            }

            if (! DB::table('class_subject')->where('school_id', $this->context->idOrFail())->where('school_class_id', $class->getKey())->where('subject_id', $subject->getKey())->exists()) {
                throw ValidationException::withMessages(['subject_id' => "{$subject->name} is not taught in {$class->name}. Add it to the class's subjects first."]);
            }
        }

        $open = TeachingAssignment::query()->open()->where('school_class_id', $class->getKey())->with('staffMember:id,first_name,middle_name,last_name')->get();
        $streamId = $stream?->getKey();
        $subjectId = $subject?->getKey();
        $overlaps = fn (TeachingAssignment $a) => $a->class_stream_id === null || $streamId === null || (int) $a->class_stream_id === (int) $streamId;

        $mine = $open->where('staff_member_id', $staff->getKey());

        if ($mine->contains(fn (TeachingAssignment $a) => (int) $a->class_stream_id === (int) $streamId && (int) $a->subject_id === (int) $subjectId)) {
            throw ValidationException::withMessages(['school_class_id' => 'This assignment already exists.']);
        }

        // Already covered by a wider assignment of the same teacher (the whole class, or every subject).
        if ($mine->contains(fn (TeachingAssignment $a) => ($a->class_stream_id === null || (int) $a->class_stream_id === (int) $streamId)
            && ($a->subject_id === null || (int) $a->subject_id === (int) $subjectId) && $overlaps($a))) {
            throw ValidationException::withMessages(['school_class_id' => "{$staff->full_name} already teaches this through a wider assignment in {$class->name}."]);
        }

        if ($subject !== null && ! $this->policy->sharedSubjectTeaching()) {
            $taken = $open->first(fn (TeachingAssignment $a) => (int) $a->staff_member_id !== (int) $staff->getKey()
                && (int) $a->subject_id === (int) $subjectId && $overlaps($a));

            if ($taken !== null) {
                $where = $class->name.($taken->class_stream_id ? ' '.ClassStream::query()->whereKey($taken->class_stream_id)->value('name') : '');

                throw ValidationException::withMessages(['subject_id' => "{$subject->name} in {$where} is already taught by {$taken->staffMember?->full_name}. Reassign it instead, or allow shared subject teaching in Settings → Academic policies."]);
            }
        }
    }

    private function open(User $actor, StaffMember $staff, SchoolClass $class, ?ClassStream $stream, ?Subject $subject, ?string $startsOn): TeachingAssignment
    {
        try {
            $assignment = (new TeachingAssignment)->forceFill([
                'staff_member_id' => $staff->getKey(),
                'school_class_id' => $class->getKey(),
                'class_stream_id' => $stream?->getKey(),
                'subject_id' => $subject?->getKey(),
                'starts_on' => $startsOn ? CarbonImmutable::parse($startsOn)->toDateString() : CarbonImmutable::today()->toDateString(),
                'created_by' => $actor->getKey(),
            ]);
            $assignment->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['school_class_id' => 'This assignment already exists.']);
        }

        return $assignment;
    }

    private function close(User $actor, TeachingAssignment $assignment, ?string $reason): void
    {
        $today = CarbonImmutable::today();
        $ended = $assignment->starts_on !== null && $today->lt($assignment->starts_on) ? CarbonImmutable::parse($assignment->starts_on) : $today;

        $assignment->forceFill(['ended_on' => $ended->toDateString(), 'end_reason' => $reason, 'ended_by' => $actor->getKey()])->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(TeachingAssignment $assignment): array
    {
        $assignment->loadMissing(['schoolClass:id,name', 'stream:id,name', 'subject:id,name']);

        return [
            'class' => $assignment->schoolClass?->name,
            'stream' => $assignment->stream?->name,
            'subject' => $assignment->subject?->name,
        ];
    }
}
