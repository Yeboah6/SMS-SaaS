<?php

namespace App\Enums\Sms;

use App\Enums\Concerns\HasLabels;

/** Phase 13. A bulk send: queued after confirmation, sending while its messages go out, then completed. */
enum SmsBatchStatus: string
{
    use HasLabels;

    case Queued = 'queued';
    case Sending = 'sending';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
