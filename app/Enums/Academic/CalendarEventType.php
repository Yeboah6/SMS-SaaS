<?php

namespace App\Enums\Academic;

use App\Enums\Concerns\HasLabels;

enum CalendarEventType: string
{
    use HasLabels;

    case Holiday = 'holiday';
    case SchoolEvent = 'school_event';
    case AcademicDate = 'academic_date';
    case Examination = 'examination';
    case Meeting = 'meeting';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Holiday => 'Holiday',
            self::SchoolEvent => 'School event',
            self::AcademicDate => 'Important academic date',
            self::Examination => 'Examination (external)',
            self::Meeting => 'Meeting',
            self::Other => 'Other',
        };
    }
}
