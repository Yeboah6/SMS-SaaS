<?php

namespace App\Services\People;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/** Permission checks repeated inside the services, so a missing route guard can never open an operation. */
trait AuthorizesActions
{
    protected function authorize(User $actor, Permission $permission, string $message = 'You do not have permission to do this.'): void
    {
        if (! $actor->hasPermissionTo($permission->value)) {
            throw new AuthorizationException($message);
        }
    }

    protected function allows(User $actor, Permission $permission): bool
    {
        return $actor->hasPermissionTo($permission->value);
    }
}
