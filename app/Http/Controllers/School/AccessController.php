<?php

namespace App\Http\Controllers\School;

use App\Enums\InvitationStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Access\SchoolInvitation;
use App\Models\Access\SchoolMembership;
use App\Services\Authorization\RoleAssignmentPolicy;
use App\Services\Authorization\RoleManagementService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class AccessController extends Controller
{
    public function __invoke(Request $request, RoleManagementService $roles, RoleAssignmentPolicy $policy): Response
    {
        $user = $request->user();

        return Inertia::render('school/access/index', [
            'roles' => $roles->roles()->map(fn (Role $role): array => [
                'id' => $role->getKey(),
                'name' => $role->name,
                'system' => $roles->isSystem($role),
                // Whether this user may give the role out (invite to it, assign it). The services check again.
                'assignable' => $policy->canAssign($user, $role),
                'permissions' => $role->permissions->pluck('name')->sort()->values()->all(),
                'members' => $role->users()->count(),
            ])->all(),
            'members' => SchoolMembership::query()->with('user.roles')->orderBy('id')->get()->map(fn (SchoolMembership $m): array => [
                'id' => $m->public_id,
                'name' => $m->user->name,
                'email' => $m->user->email,
                'status' => $m->status->value,
                'roles' => $m->user->roles->pluck('name')->sort()->values()->all(),
            ])->all(),
            'invitations' => SchoolInvitation::query()->with('intendedRole')->where('status', InvitationStatus::Pending->value)->latest()->get()->map(fn (SchoolInvitation $i): array => [
                'id' => $i->public_id,
                'email' => $i->email,
                'role' => $i->intendedRole?->name,
                'expiresAt' => $i->expires_at->toIso8601String(),
                'expired' => $i->isExpired(),
            ])->all(),
            'grantablePermissions' => collect(Permission::schoolValues())->filter(fn (string $name): bool => $user->hasPermissionTo($name))->values()->all(),
        ]);
    }
}
