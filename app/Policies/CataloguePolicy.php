<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;

/** Plans and add-ons: viewing needs the subscriptions view permission, any change needs platform.plans.manage. */
class CataloguePolicy
{
    public function __construct(private readonly SchoolContext $context) {}

    public function viewAny(User $user): bool
    {
        return $this->context->isPlatform() && $user->hasPermissionTo(Permission::PlatformSubscriptionsView->value);
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user): bool
    {
        return $this->context->isPlatform() && $user->hasPermissionTo(Permission::PlatformPlansManage->value);
    }
}
