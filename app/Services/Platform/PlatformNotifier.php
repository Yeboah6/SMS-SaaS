<?php

namespace App\Services\Platform;

use App\Enums\NotificationCategory;
use App\Enums\Permission;
use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\Platform\PlatformAlert;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\Notification;

/** Sends platform notifications to every active administrator who may use the notification centre. */
class PlatformNotifier
{
    private const PREFERENCE = [
        'school_registration' => 'notifications.school_registration',
        'school_status' => 'notifications.school_status',
        'support' => 'notifications.support',
    ];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly PlatformSettings $settings,
    ) {}

    public function notify(NotificationCategory $category, string $title, string $body, ?string $url = null): void
    {
        $preference = self::PREFERENCE[$category->value] ?? null;

        if ($preference !== null && ! $this->settings->get($preference)) {
            return;
        }

        $recipients = $this->context->runAsPlatform(
            fn () => User::query()->permission(Permission::PlatformNotificationsView->value)->where('status', UserStatus::Active->value)->get(),
        );

        Notification::send($recipients, new PlatformAlert($category, $title, $body, $url));
    }
}
