<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;

/**
 * Who may see and change a school's subscription. Inside a school request only that school's own subscription
 * permissions count (and only for that school); in the platform context only platform permissions count.
 */
class SchoolSubscriptionPolicy
{
    public function __construct(private readonly SchoolContext $context) {}

    public function viewAny(User $user): bool
    {
        return $this->context->isPlatform() && $user->hasPermissionTo(Permission::PlatformSubscriptionsView->value);
    }

    public function view(User $user, School $school): bool
    {
        return $this->check($user, $school, Permission::SubscriptionView, Permission::PlatformSubscriptionsView);
    }

    /** Request trials, subscriptions, plan changes, add-ons and cancellation. */
    public function manage(User $user, School $school): bool
    {
        return $this->check($user, $school, Permission::SubscriptionManage, Permission::PlatformSubscriptionsManage);
    }

    /** Platform-only actions: suspension, negotiated terms, add-on removal and service delivery. */
    public function administer(User $user, School $school): bool
    {
        return $this->context->isPlatform() && $user->hasPermissionTo(Permission::PlatformSubscriptionsManage->value);
    }

    /** Negotiated (Enterprise) prices also need the billing permission. */
    public function setCommercialTerms(User $user): bool
    {
        return $this->context->isPlatform()
            && $user->hasPermissionTo(Permission::PlatformSubscriptionsManage->value)
            && $user->hasPermissionTo(Permission::PlatformBillingManage->value);
    }

    private function check(User $user, School $school, Permission $school_permission, Permission $platform_permission): bool
    {
        if ($this->context->hasSchool()) {
            return $this->context->id() === $school->getKey() && $user->hasPermissionTo($school_permission->value);
        }

        return $this->context->isPlatform() && $user->hasPermissionTo($platform_permission->value);
    }
}
