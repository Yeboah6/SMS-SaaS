<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

enum ImportStatus: string
{
    use HasLabels;

    /** Uploaded and validated; waiting for the administrator to confirm. */
    case Previewed = 'previewed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    /** Refused as a whole (for example: not enough student capacity). Nothing was imported. */
    case Failed = 'failed';
}
