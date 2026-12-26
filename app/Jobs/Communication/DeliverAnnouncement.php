<?php

namespace App\Jobs\Communication;

use App\Enums\Communication\AnnouncementStatus;
use App\Enums\Communication\CommunicationChannel;
use App\Enums\Communication\MessageCategory;
use App\Jobs\Concerns\TenantAware;
use App\Models\Communication\Announcement;
use App\Models\Communication\AnnouncementRecipient;
use App\Models\User;
use App\Services\Communication\OutgoingMessage;
use App\Services\Communication\SchoolNotifier;
use App\Services\Portal\PortalAccess;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Phase 12. Notifies the recipients of a published announcement (in the app, and by email when the announcement asks
 * for it), in chunks, inside the school it was published in (TenantAware restores it on the worker). Each person gets
 * each channel at most once (dedupe key per announcement), so a retried job never sends twice. The announcement itself
 * is already visible to its recipients in their portal before this runs. SMS is not used here (see handle()).
 */
class DeliverAnnouncement implements ShouldQueue
{
    use Queueable, TenantAware;

    public int $tries = 3;

    public function __construct(public readonly int $announcementId)
    {
        $this->captureSchoolContext();
        $this->afterCommit();
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(SchoolNotifier $notifier, PortalAccess $portal, SchoolContext $context): void
    {
        $announcement = Announcement::query()->find($this->announcementId);

        if ($announcement === null || $announcement->status !== AnnouncementStatus::Published) {
            return;
        }

        $school = $context->schoolOrFail();
        // Phase 13: publishing never sends SMS by itself. A text to a whole audience costs credits, so it goes through
        // bulk SMS (count, cost and an explicit confirmation); staff can start one from the announcement.
        $channels = $announcement->send_email ? [CommunicationChannel::InApp, CommunicationChannel::Email] : [CommunicationChannel::InApp];
        $message = new OutgoingMessage(
            MessageCategory::Announcements,
            'announcement.published',
            actionText: 'Read the announcement',
            dedupeKey: 'announcement:'.$announcement->getKey(),
            source: $announcement,
            channels: $channels,
        );
        $body = Str::limit($announcement->body, 1500);

        AnnouncementRecipient::query()->where('announcement_id', $announcement->getKey())->orderBy('id')
            ->chunkById(200, function ($rows) use ($notifier, $portal, $message, $announcement, $school, $body) {
                $users = User::query()->whereIn('id', $rows->pluck('user_id'))->get();
                $staff = array_flip($portal->dashboardUserIds($users->modelKeys()));

                $notifier->send($message, $users, fn (User $user) => [
                    'subject' => ($announcement->is_important ? 'Important: ' : '').$announcement->title,
                    'body' => $body."\n— ".$school->name,
                    'url' => (isset($staff[$user->getKey()]) ? '/school/announcements/' : '/portal/announcements/').$announcement->public_id,
                ]);
            });
    }
}
