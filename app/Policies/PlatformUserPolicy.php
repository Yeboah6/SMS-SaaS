<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;

/** Authorization for managing platform administrator accounts (registered for the User model). */
class PlatformUserPolicy
{
    public function viewAnyPlatformUsers(User $user): bool
    {
        return $user->hasPermissionTo(Permission::PlatformUsersView->value);
    }

    public function createPlatformUser(User $user): bool
    {
        return $user->hasPermissionTo(Permission::PlatformAdminsManage->value);
    }

    public function assignPlatformRole(User $user, User $target): bool
    {
        return $user->hasPermissionTo(Permission::PlatformAdminsManage->value);
    }

    /**
     * Suspending or reactivating a platform account: never your own, and never an account that holds
     * platform permissions you do not hold yourself (so only a Super Admin can touch a Super Admin).
     */
    public function manageAccount(User $user, User $target): bool
    {
        if (! $user->hasPermissionTo(Permission::PlatformUsersManage->value) || $user->is($target)) {
            return false;
        }

        foreach ($target->getAllPermissions()->pluck('name') as $name) {
            if (! $user->hasPermissionTo($name)) {
                return false;
            }
        }

        return true;
    }
}
