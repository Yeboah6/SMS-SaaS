<?php

namespace App\Services\Authorization;

use App\Enums\Permission;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * School role management. Every method re-checks the actor's permission on the server and enforces the
 * boundaries: school permissions only, nothing the actor does not hold, no self-service grants, system roles fixed.
 */
class RoleManagementService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly SchoolMembershipService $memberships,
        private readonly AuditLogger $audit,
        private readonly RoleAssignmentPolicy $policy,
    ) {}

    /** @return Collection<int, Role> */
    public function roles(): Collection
    {
        return Role::query()
            ->where(config('permission.column_names.team_foreign_key'), $this->context->idOrFail())
            ->with('permissions')
            ->orderBy('name')
            ->get();
    }

    public function find(int|string $id): Role
    {
        return Role::query()
            ->where(config('permission.column_names.team_foreign_key'), $this->context->idOrFail())
            ->findOrFail($id);
    }

    public function isSystem(Role $role): bool
    {
        return in_array($role->name, [...SchoolRole::values(), ...PlatformRole::values()], true);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    public function create(User $actor, string $name, array $permissions): Role
    {
        $this->authorise($actor, Permission::RolesManage);
        $name = $this->validName($name);
        $permissions = $this->grantable($actor, $permissions);

        $role = Role::create([
            'name' => $name,
            'guard_name' => config('access.guard'),
            config('permission.column_names.team_foreign_key') => $this->context->idOrFail(),
        ]);
        $role->syncPermissions($permissions);

        $this->audit->record('role.created', $role, ['name' => $name, 'permissions' => $permissions], null, $actor);

        return $role;
    }

    /**
     * @param  array<int, string>  $permissions
     */
    public function update(User $actor, Role $role, string $name, array $permissions): Role
    {
        $this->authorise($actor, Permission::RolesManage);
        $this->assertCustomSchoolRole($role);
        $name = $this->validName($name, $role);
        $permissions = $this->grantable($actor, $permissions);
        $before = $role->permissions->pluck('name')->sort()->values()->all();

        $role->forceFill(['name' => $name])->save();
        $role->syncPermissions($permissions);

        $this->audit->record('role.updated', $role, ['name' => $name, 'before' => $before, 'after' => collect($permissions)->sort()->values()->all()], null, $actor);

        return $role;
    }

    public function delete(User $actor, Role $role): void
    {
        $this->authorise($actor, Permission::RolesManage);
        $this->assertCustomSchoolRole($role);

        if ($role->users()->exists()) {
            throw ValidationException::withMessages(['role' => 'This role is still assigned to members.']);
        }

        $this->audit->record('role.deleted', $role, ['name' => $role->name], null, $actor);
        $role->delete();
    }

    public function assign(User $actor, User $target, Role $role): void
    {
        $this->authorise($actor, Permission::RolesManage);
        $this->assertSchoolRole($role);

        if ($actor->is($target)) {
            throw new AuthorizationException('You cannot assign roles to yourself.');
        }

        if (! $this->memberships->grantsAccess($target)) {
            throw ValidationException::withMessages(['user' => 'Roles can only be assigned to active members of this school.']);
        }

        $this->assertActorMayGiveOut($actor, $role);
        $this->assertActorManages($actor, $target);

        $this->context->runAs($this->context->schoolOrFail(), fn () => $target->assignRole($role));
        $this->audit->record('role.assigned', $role, ['user_id' => $target->getKey(), 'role' => $role->name], null, $actor);
    }

    public function remove(User $actor, User $target, Role $role): void
    {
        $this->authorise($actor, Permission::RolesManage);
        $this->assertSchoolRole($role);
        $this->assertActorMayGiveOut($actor, $role);
        $this->assertActorManages($actor, $target);

        $this->context->runAs($this->context->schoolOrFail(), fn () => $target->removeRole($role));
        $this->audit->record('role.removed', $role, ['user_id' => $target->getKey(), 'role' => $role->name], null, $actor);
    }

    private function authorise(User $actor, Permission $permission): void
    {
        $this->context->schoolOrFail();

        if (! $actor->hasPermissionTo($permission->value)) {
            throw new AuthorizationException('You do not have permission to do that.');
        }
    }

    private function assertSchoolRole(Role $role): void
    {
        if ((int) $role->getAttribute(config('permission.column_names.team_foreign_key')) !== $this->context->idOrFail()
            || $role->guard_name !== config('access.guard')) {
            throw new AuthorizationException('That role does not belong to this school.');
        }
    }

    private function assertCustomSchoolRole(Role $role): void
    {
        $this->assertSchoolRole($role);

        if ($this->isSystem($role)) {
            throw new AuthorizationException('System roles cannot be changed or deleted.');
        }
    }

    /** The actor must be allowed to give out the role (RoleAssignmentPolicy) before assigning or removing it. */
    private function assertActorMayGiveOut(User $actor, Role $role): void
    {
        if (! $this->policy->canAssign($actor, $role)) {
            throw new AuthorizationException('You cannot manage a role that has more permissions than you.');
        }
    }

    /** Nobody changes the roles of a member whose access they could not have given (a Proprietor, for example). */
    private function assertActorManages(User $actor, User $target): void
    {
        if (! $this->policy->canManage($actor, $target)) {
            throw new AuthorizationException('You cannot change the roles of someone with more permissions than you.');
        }
    }

    /**
     * @param  array<int, string>  $permissions
     * @return array<int, string>
     */
    private function grantable(User $actor, array $permissions): array
    {
        $permissions = array_values(array_unique($permissions));

        foreach ($permissions as $name) {
            if (! in_array($name, Permission::schoolValues(), true)) {
                throw ValidationException::withMessages(['permissions' => "\"{$name}\" is not a school permission."]);
            }

            if (! Permission::isBaseline($name) && ! $actor->hasPermissionTo($name)) {
                throw new AuthorizationException('You cannot grant permissions you do not have.');
            }
        }

        return $permissions;
    }

    private function validName(string $name, ?Role $ignore = null): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 100) {
            throw ValidationException::withMessages(['name' => 'Enter a role name of up to 100 characters.']);
        }

        $reserved = collect([...SchoolRole::values(), ...PlatformRole::values()])->contains(fn (string $r) => strcasecmp($r, $name) === 0);
        $taken = Role::query()
            ->where(config('permission.column_names.team_foreign_key'), $this->context->idOrFail())
            ->where('name', $name)
            ->when($ignore, fn ($q) => $q->whereKeyNot($ignore->getKey()))
            ->exists();

        if ($reserved || $taken) {
            throw ValidationException::withMessages(['name' => 'That role name is not available.']);
        }

        return $name;
    }
}
