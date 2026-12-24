<?php

namespace App\Enums\Academic;

use App\Enums\Concerns\HasLabels;

/** How a component mark counts: a score, absent (counts as zero) or exempt (the component is left out and the other weights are scaled up). */
enum MarkStatus: string
{
    use HasLabels;

    case Scored = 'scored';
    case Absent = 'absent';
    case Exempt = 'exempt';
}
