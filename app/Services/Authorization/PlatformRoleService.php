<?php

namespace App\Services\Authorization;

use App\Enums\Permission;
use App\Enums\PlatformRole;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/** Assigning platform roles. Only platform administrators with `platform.admins.manage` can use it. */
class PlatformRoleService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly AuditLogger $audit,
    ) {}

    public function assign(User $actor, User $target, PlatformRole $role): void
    {
        $this->context->runAsPlatform(function () use ($actor, $target, $role): void {
            $this->authorise($actor, $role);

            if ($actor->is($target)) {
                throw new AuthorizationException('You cannot change your own platform roles.');
            }

            if (! $target->isActive()) {
                throw new AuthorizationException('Platform roles can only be given to active accounts.');
            }

            $target->assignRole($this->roleModel($role));
            $this->audit->record('platform.role.assigned', $target, ['role' => $role->value], null, $actor);
        });
    }

    public function remove(User $actor, User $target, PlatformRole $role): void
    {
        $this->context->runAsPlatform(function () use ($actor, $target, $role): void {
            $this->authorise($actor, $role);

            if ($actor->is($target)) {
                throw new AuthorizationException('You cannot change your own platform roles.');
            }

            if ($role === PlatformRole::SuperAdmin && $this->superAdminCount() <= 1) {
                throw new AuthorizationException('The last Super Admin cannot be removed.');
            }

            $target->removeRole($this->roleModel($role));
            $this->audit->record('platform.role.removed', $target, ['role' => $role->value], null, $actor);
        });
    }

    public function superAdminCount(): int
    {
        $roleId = $this->roleModel(PlatformRole::SuperAdmin)->getKey();

        return DB::table(config('permission.table_names.model_has_roles'))->where('role_id', $roleId)->count();
    }

    private function authorise(User $actor, PlatformRole $role): void
    {
        if (! $actor->hasPermissionTo(Permission::PlatformAdminsManage->value)) {
            throw new AuthorizationException('You do not have permission to manage platform roles.');
        }

        foreach ($role->permissions() as $permission) {
            if (! $actor->hasPermissionTo($permission->value)) {
                throw new AuthorizationException('You cannot grant a role with more permissions than you have.');
            }
        }
    }

    private function roleModel(PlatformRole $role): Role
    {
        return Role::query()
            ->where('name', $role->value)
            ->where('guard_name', config('access.guard'))
            ->where(config('permission.column_names.team_foreign_key'), config('access.platform_team_id'))
            ->firstOrFail();
    }
}
