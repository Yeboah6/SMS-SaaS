<?php

namespace App\Enums\Communication;

use App\Enums\Concerns\HasLabels;

/**
 * Phase 12. A draft can be edited, scheduled or published. A scheduled announcement is published by the scheduler at
 * its time (or earlier by hand) and can still be edited or taken back to draft until then. Publishing fixes the
 * recipients; a published announcement can only be archived, which hides it from the portals but keeps it on record.
 */
enum AnnouncementStatus: string
{
    use HasLabels;

    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Published = 'published';
    case Archived = 'archived';

    public function editable(): bool
    {
        return in_array($this, [self::Draft, self::Scheduled], true);
    }
}
