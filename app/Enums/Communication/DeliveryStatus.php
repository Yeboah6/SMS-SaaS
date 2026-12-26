<?php

namespace App\Enums\Communication;

use App\Enums\Concerns\HasLabels;

/**
 * Phase 12. A delivery is "sent" only when the channel reports success: for email, when the mailer has handed the
 * message to the mail transport (which is not proof that it reached the inbox). A job that gives up marks it "failed";
 * nothing marks a failure as sent. "Skipped" records a message that was not sent, with the reason (no email address,
 * the channel switched off, SMS not available yet).
 */
enum DeliveryStatus: string
{
    use HasLabels;

    case Queued = 'queued';
    case Sent = 'sent';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
