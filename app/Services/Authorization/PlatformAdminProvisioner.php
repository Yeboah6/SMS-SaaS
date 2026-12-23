<?php

namespace App\Services\Authorization;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/** Creates the first (or an additional) Super Admin. Used by the console command only; there is no web entry point. */
class PlatformAdminProvisioner
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly PermissionSynchroniser $synchroniser,
        private readonly PlatformRoleService $roles,
        private readonly AuditLogger $audit,
    ) {}

    public function superAdminExists(): bool
    {
        return $this->context->runAsPlatform(function (): bool {
            $this->synchroniser->platformRoles();

            return $this->roles->superAdminCount() > 0;
        });
    }

    /** Creates the account when it does not exist (password required) and gives it the Super Admin role. */
    public function provision(string $email, string $name, ?string $password): User
    {
        $email = strtolower(trim($email));

        return $this->context->runAsPlatform(function () use ($email, $name, $password): User {
            $this->synchroniser->platformRoles();

            $user = User::query()->where('email', $email)->first();

            if ($user === null) {
                if ($password === null) {
                    throw new \InvalidArgumentException('A password is required to create a new account.');
                }

                $user = (new User)->forceFill([
                    'name' => $name,
                    'email' => $email,
                    'password' => Hash::make($password),
                    'status' => UserStatus::Active,
                    'email_verified_at' => now(),
                ]);
                $user->save();
            }

            $user->assignRole(Role::query()
                ->where('name', PlatformRole::SuperAdmin->value)
                ->where('guard_name', config('access.guard'))
                ->where(config('permission.column_names.team_foreign_key'), config('access.platform_team_id'))
                ->firstOrFail());

            $this->audit->record('platform.super_admin.provisioned', $user, ['email' => $email], null, $user);

            return $user;
        });
    }
}
