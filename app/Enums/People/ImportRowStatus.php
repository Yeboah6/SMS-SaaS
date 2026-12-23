<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

enum ImportRowStatus: string
{
    use HasLabels;

    case Valid = 'valid';
    case Invalid = 'invalid';
    case Duplicate = 'duplicate';
    case Imported = 'imported';
    /** Valid but not imported because the import was cancelled or refused. */
    case Skipped = 'skipped';
}
