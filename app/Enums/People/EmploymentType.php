<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

enum EmploymentType: string
{
    use HasLabels;

    case FullTime = 'full_time';
    case PartTime = 'part_time';
    case Contract = 'contract';
    case NationalService = 'national_service';
    case Volunteer = 'volunteer';
    case Other = 'other';
}
