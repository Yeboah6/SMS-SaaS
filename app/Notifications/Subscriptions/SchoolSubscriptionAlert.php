<?php

namespace App\Notifications\Subscriptions;

use Illuminate\Notifications\Notification;

/**
 * An in-app subscription notice for the people who manage a school's subscription. Stored with the database channel
 * and tagged with the school, so it is only ever shown inside that school.
 */
class SchoolSubscriptionAlert extends Notification
{
    public function __construct(
        private readonly int $schoolId,
        private readonly string $event,
        private readonly string $title,
        private readonly string $body,
        private readonly ?string $url = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'category' => 'subscription',
            'scope' => 'school',
            'school_id' => $this->schoolId,
            'event' => $this->event,
            'title' => $this->title,
            'body' => $this->body,
            'url' => $this->url,
        ];
    }
}
