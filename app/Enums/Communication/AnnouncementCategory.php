<?php

namespace App\Enums\Communication;

use App\Enums\Concerns\HasLabels;

/** Phase 12. What an announcement is about, shown as a label and used to group announcements in the portals. */
enum AnnouncementCategory: string
{
    use HasLabels;

    case General = 'general';
    case Academic = 'academic';
    case Examination = 'examination';
    case Event = 'event';
    case Finance = 'finance';
}
