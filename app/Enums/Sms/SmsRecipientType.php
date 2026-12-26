<?php

namespace App\Enums\Sms;

use App\Enums\Concerns\HasLabels;

/** Phase 13. Which school record a text was addressed to (the number comes from that record). */
enum SmsRecipientType: string
{
    use HasLabels;

    case Guardian = 'guardian';
    case Staff = 'staff';
    case Student = 'student';
    case Member = 'member';
}
