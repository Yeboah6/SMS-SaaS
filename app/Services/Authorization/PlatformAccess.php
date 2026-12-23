<?php

namespace App\Services\Authorization;

use App\Enums\Permission;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;

/**
 * Platform-level checks. They always run in the platform context, whatever the current request is. A permission
 * missing from the database counts as not granted (checkPermissionTo), so sign-in and platform pages never fail on it.
 */
class PlatformAccess
{
    public function __construct(private readonly SchoolContext $context) {}

    public function can(User $user, Permission|string $permission): bool
    {
        return $this->context->runAsPlatform(fn (): bool => $user->checkPermissionTo($permission instanceof Permission ? $permission->value : $permission));
    }

    public function hasAnyPlatformPermission(User $user): bool
    {
        return $this->context->runAsPlatform(fn (): bool => collect(Permission::platform())
            ->contains(fn (Permission $p): bool => $user->checkPermissionTo($p->value)));
    }
}
