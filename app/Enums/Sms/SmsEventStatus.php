<?php

namespace App\Enums\Sms;

use App\Enums\Concerns\HasLabels;

/**
 * Phase 13. A received delivery report. "Rejected": the signature did not verify (nothing was changed); "unmatched":
 * signed, but for a message id we do not know; "ignored": a report that changes nothing (the message already has a
 * final status, or the report is not a delivery status).
 */
enum SmsEventStatus: string
{
    use HasLabels;

    case Processed = 'processed';
    case Unmatched = 'unmatched';
    case Rejected = 'rejected';
    case Ignored = 'ignored';
}
