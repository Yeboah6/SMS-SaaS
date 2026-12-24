<?php

namespace App\Enums\Academic;

use App\Enums\Concerns\HasLabels;

/** Draft cards collect remarks; published cards are frozen; withdrawn cards (results corrected) are kept as history. */
enum ReportCardStatus: string
{
    use HasLabels;

    case Draft = 'draft';
    case Published = 'published';
    case Withdrawn = 'withdrawn';
}
