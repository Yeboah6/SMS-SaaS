<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

/** Teachers and other staff share one staff record; the category says which. */
enum StaffCategory: string
{
    use HasLabels;

    case Teaching = 'teaching';
    case NonTeaching = 'non_teaching';

    public function label(): string
    {
        return $this === self::Teaching ? 'Teacher' : 'Non-teaching staff';
    }
}
