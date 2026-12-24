<?php

namespace App\Enums\Academic;

use App\Enums\Concerns\HasLabels;

/** A daily attendance mark, for students and staff. Which statuses a school offers is set in Settings → Attendance. */
enum AttendanceStatus: string
{
    use HasLabels;

    case Present = 'present';
    case Absent = 'absent';
    case Late = 'late';
    case Excused = 'excused';
    case Sick = 'sick';

    /** Marks that count as attending (late arrivals were there). */
    public function attended(): bool
    {
        return in_array($this, [self::Present, self::Late], true);
    }

    /** @return array<int, string> */
    public static function attendedValues(): array
    {
        return [self::Present->value, self::Late->value];
    }
}
