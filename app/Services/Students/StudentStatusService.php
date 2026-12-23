<?php

namespace App\Services\Students;

use App\Enums\People\EnrolmentStatus;
use App\Enums\People\StudentStatus;
use App\Enums\Permission;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Status transitions (StudentStatus::allowedTransitions()). Leaving the school ends the active enrolment, which frees
 * the place; suspension keeps the enrolment and the place. Admission and re-enrolment go through EnrolmentService.
 */
class StudentStatusService
{
    use AuthorizesActions;

    public function __construct(private readonly EnrolmentService $enrolments, private readonly AuditLogger $audit) {}

    public function change(User $actor, Student $student, StudentStatus $to, string $reason, ?string $effective = null): Student
    {
        $this->authorize($actor, Permission::StudentsChangeStatus);

        $on = $effective ? CarbonImmutable::parse($effective)->startOfDay() : CarbonImmutable::today();

        if ($on->isFuture()) {
            throw ValidationException::withMessages(['effective_on' => 'The date cannot be in the future.']);
        }

        return DB::transaction(function () use ($actor, $student, $to, $reason, $on) {
            $student = Student::query()->whereKey($student->getKey())->lockForUpdate()->firstOrFail();
            $from = $student->status;

            if (! in_array($to, $from->allowedTransitions(), true)) {
                throw ValidationException::withMessages(['status' => match (true) {
                    $to === StudentStatus::Active && $from === StudentStatus::Applicant => 'Admit the student by enrolling them in a class.',
                    $to === StudentStatus::Active && $from->leavesSchool() => 'Re-enrol the student to make them active again.',
                    default => "A student who is {$from->label()} cannot become {$to->label()}.",
                }]);
            }

            if ($to === StudentStatus::Active && ! StudentEnrolment::query()->where('student_id', $student->getKey())->active()->exists()) {
                throw ValidationException::withMessages(['status' => 'The student has no active enrolment. Re-enrol them instead.']);
            }

            $ended = $to->leavesSchool() ? $this->enrolments->endActive($actor, $student, EnrolmentStatus::forLeaving($to), $on, $reason) : null;

            $student->forceFill(['status' => $to, 'status_changed_at' => now()])->save();

            $this->audit->record('students.status_changed', $student, [
                'from' => $from->value,
                'to' => $to->value,
                'effective_on' => $on->toDateString(),
                'reason' => $reason,
                'enrolment_ended' => $ended?->public_id,
            ], actor: $actor);

            return $student;
        });
    }
}
