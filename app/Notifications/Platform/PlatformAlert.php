<?php

namespace App\Notifications\Platform;

use App\Enums\NotificationCategory;
use Illuminate\Notifications\Notification;

/** An in-app notification for platform administrators, stored with the standard database channel. */
class PlatformAlert extends Notification
{
    public function __construct(
        private readonly NotificationCategory $category,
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
            'category' => $this->category->value,
            'title' => $this->title,
            'body' => $this->body,
            'url' => $this->url,
        ];
    }
}
