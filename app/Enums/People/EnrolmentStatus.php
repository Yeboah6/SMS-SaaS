<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

enum EnrolmentStatus: string
{
    use HasLabels;

    /** The student's current enrolment. At most one per student (database enforced); only these count for capacity. */
    case Active = 'active';
    case Completed = 'completed';
    case Transferred = 'transferred';
    case Withdrawn = 'withdrawn';
    /** Ended because the student became inactive or the enrolment was entered by mistake. */
    case Ended = 'ended';

    public static function forLeaving(StudentStatus $status): self
    {
        return match ($status) {
            StudentStatus::Graduated => self::Completed,
            StudentStatus::Transferred => self::Transferred,
            StudentStatus::Withdrawn => self::Withdrawn,
            default => self::Ended,
        };
    }
}
