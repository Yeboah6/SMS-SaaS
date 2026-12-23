<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

/** Status of a class, stream or subject: inactive ones are kept for history but not offered for new records. */
enum RecordStatus: string
{
    use HasLabels;

    case Active = 'active';
    case Inactive = 'inactive';
}
