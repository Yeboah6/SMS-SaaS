<?php

namespace App\Services\Authorization;

use App\Enums\Permission;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\Platform\School;
use App\Services\Tenancy\SchoolContext;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates the permission catalogue and the system roles. Idempotent: existing roles are never modified,
 * so later customisation is not overwritten; only missing roles are created (with their default permissions).
 */
class PermissionSynchroniser
{
    public function __construct(private readonly SchoolContext $context) {}

    /**
     * Creates any missing permission rows and returns the names that did not exist before.
     *
     * @return array<int, string>
     */
    public function permissions(): array
    {
        $created = [];

        foreach (Permission::cases() as $permission) {
            if (! PermissionModel::query()->where('name', $permission->value)->where('guard_name', config('access.guard'))->exists()) {
                $created[] = $permission->value;
            }

            PermissionModel::findOrCreate($permission->value, config('access.guard'));
        }

        $this->flush();

        return $created;
    }

    /**
     * Gives permissions that are new in this release to the system roles whose defaults include them.
     * Permissions that already existed are never touched, so later customisation is preserved.
     *
     * @param  array<int, string>  $newPermissions
     */
    public function grantNewDefaults(array $newPermissions): void
    {
        if ($newPermissions === []) {
            return;
        }

        $this->context->runAsPlatform(function () use ($newPermissions): void {
            foreach (PlatformRole::cases() as $role) {
                $grant = $this->intersect($role->permissions(), $newPermissions);

                if ($grant === []) {
                    continue;
                }

                // Eager load: one role row per school, and lazy loading is disabled outside production.
                $this->roleQuery($role->value, (int) config('access.platform_team_id'))->with('permissions')->get()
                    ->each(fn (Role $model) => $model->givePermissionTo($grant));
            }

            foreach (SchoolRole::cases() as $role) {
                $grant = $this->intersect($role->permissions(), $newPermissions);

                if ($grant === []) {
                    continue;
                }

                $this->roleQuery($role->value, null)->with('permissions')->get()
                    ->each(fn (Role $model) => $model->givePermissionTo($grant));
            }

            $this->flush();
        });
    }

    /**
     * @param  array<int, Permission>  $defaults
     * @param  array<int, string>  $new
     * @return array<int, string>
     */
    private function intersect(array $defaults, array $new): array
    {
        return array_values(array_intersect(array_map(fn (Permission $p): string => $p->value, $defaults), $new));
    }

    private function roleQuery(string $name, ?int $teamId): \Illuminate\Database\Eloquent\Builder
    {
        $teamKey = config('permission.column_names.team_foreign_key');

        return Role::query()
            ->where('name', $name)
            ->where('guard_name', config('access.guard'))
            ->when($teamId !== null, fn ($q) => $q->where($teamKey, $teamId), fn ($q) => $q->where($teamKey, '>', 0));
    }

    public function platformRoles(): void
    {
        $this->permissions();

        foreach (PlatformRole::cases() as $role) {
            $this->role($role->value, (int) config('access.platform_team_id'), $role->permissions());
        }
    }

    public function schoolRoles(School $school): void
    {
        $this->permissions();

        foreach (SchoolRole::cases() as $role) {
            $this->role($role->value, $school->getKey(), $role->permissions());
        }
    }

    public function allSchools(): void
    {
        $this->context->runAsPlatform(function () {
            School::query()->each(fn (School $school) => $this->schoolRoles($school));
        });
    }

    /**
     * @param  array<int, Permission>  $permissions
     */
    private function role(string $name, int $teamId, array $permissions): void
    {
        $role = Role::query()->firstOrCreate([
            'name' => $name,
            'guard_name' => config('access.guard'),
            config('permission.column_names.team_foreign_key') => $teamId,
        ]);

        if ($role->wasRecentlyCreated) {
            $role->givePermissionTo(array_map(fn (Permission $p): string => $p->value, $permissions));
        }

        $this->flush();
    }

    private function flush(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
