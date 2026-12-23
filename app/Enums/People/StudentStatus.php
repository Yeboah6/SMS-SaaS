<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

/** Lifecycle of a student record. Records are never deleted because a student left; the status says why. */
enum StudentStatus: string
{
    use HasLabels;

    /** Applied but not admitted: has no enrolment and takes no place. */
    case Applicant = 'applicant';
    case Active = 'active';
    /** Temporarily suspended: keeps the enrolment and the place. */
    case Suspended = 'suspended';
    case Transferred = 'transferred';
    case Withdrawn = 'withdrawn';
    case Graduated = 'graduated';
    case Inactive = 'inactive';

    /** Statuses in which the student is enrolled and occupies a place. */
    public function isEnrolled(): bool
    {
        return in_array($this, [self::Active, self::Suspended], true);
    }

    /** Statuses that end the current enrolment. */
    public function leavesSchool(): bool
    {
        return in_array($this, [self::Transferred, self::Withdrawn, self::Graduated, self::Inactive], true);
    }

    /**
     * Status changes made through StudentStatusService. Admission (applicant → active) and re-enrolment
     * (a left student → active) go through EnrolmentService because they create an enrolment.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Applicant => [self::Withdrawn, self::Inactive],
            self::Active => [self::Suspended, self::Transferred, self::Withdrawn, self::Graduated, self::Inactive],
            self::Suspended => [self::Active, self::Transferred, self::Withdrawn, self::Inactive],
            self::Transferred, self::Withdrawn, self::Graduated, self::Inactive => [],
        };
    }
}
