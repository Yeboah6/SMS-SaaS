<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

/** Employment status of a staff record. Separate from the person's global account and school membership. */
enum EmploymentStatus: string
{
    use HasLabels;

    case Active = 'active';
    case OnLeave = 'on_leave';
    case Suspended = 'suspended';
    case Resigned = 'resigned';
    case Terminated = 'terminated';
    case Retired = 'retired';
    case Inactive = 'inactive';

    /** Still employed by the school (possibly temporarily away). */
    public function isEmployed(): bool
    {
        return in_array($this, [self::Active, self::OnLeave, self::Suspended], true);
    }
}
