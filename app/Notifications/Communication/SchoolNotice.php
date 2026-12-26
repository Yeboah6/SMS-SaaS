<?php

namespace App\Notifications\Communication;

use App\Enums\Communication\MessageCategory;
use App\Notifications\Channels\SchoolDatabaseChannel;
use Illuminate\Notifications\Notification;

/**
 * Phase 12. An in-app school notification (the notification centre). Stored at once, not queued, so it appears even
 * when no queue worker is running. Holds a title, a short plain-text body and a link inside the school; nothing
 * sensitive is put in it.
 */
class SchoolNotice extends Notification
{
    public function __construct(
        private readonly int $schoolId,
        private readonly MessageCategory $category,
        private readonly string $event,
        private readonly string $title,
        private readonly string $body,
        private readonly ?string $url = null,
    ) {}

    public function schoolId(): int
    {
        return $this->schoolId;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [SchoolDatabaseChannel::class];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'scope' => 'school',
            'school_id' => $this->schoolId,
            'category' => $this->category->value,
            'event' => $this->event,
            'title' => $this->title,
            'body' => $this->body,
            'url' => $this->url,
        ];
    }
}
