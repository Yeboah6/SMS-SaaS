<?php

namespace App\Services\Payments;

use App\Enums\MembershipStatus;
use App\Enums\NotificationCategory;
use App\Enums\Permission;
use App\Enums\UserStatus;
use App\Models\Access\SchoolMembership;
use App\Models\Platform\School;
use App\Models\User;
use App\Notifications\Subscriptions\SchoolSubscriptionAlert;
use App\Services\Platform\PlatformNotifier;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Payment notices, sent after the database transaction commits and only for events that actually happened. Bodies hold
 * references and amounts only: never card, wallet or provider details.
 */
class PaymentNotifier
{
    public function __construct(private readonly PlatformNotifier $platform, private readonly SchoolContext $context) {}

    public function send(int $schoolId, string $event, string $title, string $body, bool $toPlatform = true, bool $toSchool = true): void
    {
        DB::afterCommit(function () use ($schoolId, $event, $title, $body, $toPlatform, $toSchool): void {
            $school = School::query()->find($schoolId);

            if ($school === null) {
                return;
            }

            if ($toPlatform) {
                $this->platform->notify(NotificationCategory::Payment, $title, "{$school->name}: {$body}", '/platform/billing/payments');
            }

            if ($toSchool) {
                Notification::send($this->recipients($school), new SchoolSubscriptionAlert($school->getKey(), $event, $title, $body, '/school/billing'));
            }
        });
    }

    /**
     * @return Collection<int, User>
     */
    private function recipients(School $school): Collection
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
