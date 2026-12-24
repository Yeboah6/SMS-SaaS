<?php

namespace App\Enums\Academic;

use App\Enums\Concerns\HasLabels;

/** Marks of a paper are entered freely while pending; once submitted, changes are corrections that need a reason. */
enum PaperMarksStatus: string
{
    use HasLabels;

    case Pending = 'pending';
    case Submitted = 'submitted';
}
