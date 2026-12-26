<?php

namespace App\Console\Commands;

use App\Enums\Communication\AnnouncementStatus;
use App\Enums\SchoolStatus;
use App\Models\Communication\Announcement;
use App\Models\Platform\School;
use App\Services\Communication\AnnouncementService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Phase 12. Publishes scheduled announcements whose time has come, each inside its own school. Idempotent: publishing
 * locks the announcement and refuses one that is no longer scheduled, so overlapping runs cannot publish twice.
 */
class PublishScheduledAnnouncements extends Command
{
    protected $signature = 'announcements:publish-due';

    protected $description = 'Publish scheduled school announcements that are due.';

    public function handle(AnnouncementService $announcements, SchoolContext $context): int
    {
        $lock = Cache::lock('announcements:publish-due', 600);

        if (! $lock->get()) {
            $this->warn('Announcement publishing is already running.');

            return self::SUCCESS;
        }

        $published = 0;

        try {
            $schoolIds = $context->runAsPlatform(fn () => Announcement::query()->withoutSchoolScope()
                ->where('status', AnnouncementStatus::Scheduled->value)->where('publish_at', '<=', now())
                ->distinct()->pluck('school_id'));

            foreach ($schoolIds as $schoolId) {
                $school = School::query()->find($schoolId);

                if ($school !== null && in_array($school->status, [SchoolStatus::Active, SchoolStatus::Onboarding], true)) {
                    $published += $context->runAs($school, fn () => $announcements->publishDue());
                }
            }
        } finally {
            $lock->release();
        }

        $this->line("published {$published}");

        return self::SUCCESS;
    }
}
