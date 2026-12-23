<?php

namespace App\Services\Subscriptions;

use App\Enums\MembershipStatus;
use App\Enums\NotificationCategory;
use App\Enums\Permission;
use App\Enums\UserStatus;
use App\Models\Access\SchoolMembership;
use App\Models\Platform\School;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\User;
use App\Notifications\Subscriptions\SchoolSubscriptionAlert;
use App\Services\Platform\PlatformNotifier;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Sends subscription notices through the existing notification infrastructure: platform administrators get a
 * PlatformAlert (notification centre), the school's subscription managers a SchoolSubscriptionAlert.
 * Notices are sent after the surrounding transaction commits, and only for events that actually happened.
 */
class SubscriptionNotifier
{
    /** Notices the school receives. Everything is also sent to the platform. */
    private const SCHOOL_EVENTS = [
        'trial_started', 'trial_ending', 'trial_expired', 'activated', 'renewal_due', 'renewal_failed', 'grace_started',
        'grace_ending', 'expired', 'upgrade_requested', 'upgraded', 'downgrade_scheduled', 'downgrade_blocked', 'addon_purchased',
        'capacity_warning', 'capacity_reached', 'cancelled', 'reactivated', 'suspended',
    ];

    public function __construct(
        private readonly PlatformNotifier $platform,
        private readonly SchoolContext $context,
    ) {}

    public function send(SchoolSubscription $subscription, string $event, string $title, string $body, bool $payment = false): void
    {
        $schoolId = $subscription->school_id;
        $publicId = $subscription->public_id;

        DB::afterCommit(function () use ($schoolId, $publicId, $event, $title, $body, $payment): void {
            $school = School::query()->find($schoolId);

            if ($school === null) {
                return;
            }

            $this->platform->notify(
                $payment ? NotificationCategory::Payment : NotificationCategory::Subscription,
                $title,
                "{$school->name}: {$body}",
                '/platform/subscriptions/'.$publicId,
            );

            if (in_array($event, self::SCHOOL_EVENTS, true)) {
                Notification::send($this->schoolRecipients($school), new SchoolSubscriptionAlert($school->getKey(), $event, $title, $body, '/school/subscription'));
            }
        });
    }

    /**
     * Active members of the school who may view its subscription.
     *
     * @return Collection<int, User>
     */
    private function schoolRecipients(School $school): Collection
    {
        if ($this->context->hasSchool() && $this->context->id() !== $school->getKey()) {
            return collect();
        }

        return $this->context->runAs($school, function () use ($school) {
            $userIds = SchoolMembership::query()->forSchool($school)->where('status', MembershipStatus::Active->value)->pluck('user_id');

            return User::query()->whereIn('id', $userIds)->where('status', UserStatus::Active->value)->get()
                ->filter(fn (User $user): bool => $user->hasPermissionTo(Permission::SubscriptionView->value))
                ->values();
        });
    }
}
