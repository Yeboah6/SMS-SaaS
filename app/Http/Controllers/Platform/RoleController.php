<?php

namespace App\Http\Controllers\Platform;

use App\Enums\Permission;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

/**
 * Read-only view of the platform roles and permissions. Editing role permissions from the interface is
 * intentionally not offered: role contents are defined in code and role assignment happens on the user page.
 */
class RoleController extends Controller
{
    public function __invoke(): Response
    {
        $assigned = DB::table(config('permission.table_names.model_has_roles'))
            ->where(config('permission.column_names.team_foreign_key'), config('access.platform_team_id'))
            ->where('model_type', (new User)->getMorphClass())
            ->selectRaw('role_id, count(*) as total')->groupBy('role_id')->pluck('total', 'role_id');

        $roles = Role::query()
            ->where(config('permission.column_names.team_foreign_key'), config('access.platform_team_id'))
            ->with('permissions')->orderBy('id')->get();

        return Inertia::render('platform/roles/index', [
            'roles' => $roles->map(fn (Role $role): array => [
                'name' => $role->name,
                'permissions' => $role->permissions->pluck('name')->sort()->values()->all(),
                'users' => (int) ($assigned[$role->id] ?? 0),
                'system' => in_array($role->name, PlatformRole::values(), true),
            ])->all(),
            'permissions' => array_map(fn (Permission $p): string => $p->value, Permission::platform()),
        ]);
    }
}
