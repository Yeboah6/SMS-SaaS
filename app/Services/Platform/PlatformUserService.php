<?php

namespace App\Services\Platform;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\Audit\PlatformAuditLog;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\PlatformRoleService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Management of platform administrators: global accounts that hold at least one platform role.
 * Role changes always go through PlatformRoleService, which enforces the privilege rules.
 */
class PlatformUserService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly PlatformRoleService $roles,
        private readonly AuditLogger $audit,
    ) {}

    private function platformUserIds(): \Illuminate\Database\Query\Builder
    {
        return DB::table(config('permission.table_names.model_has_roles'))
            ->where(config('permission.column_names.team_foreign_key'), config('access.platform_team_id'))
            ->where('model_type', (new User)->getMorphClass())
            ->select('model_id');
    }

    /**
     * @param  array{q?: string|null, role?: string|null, status?: string|null}  $filters
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $term = trim((string) ($filters['q'] ?? ''));

        return User::query()
            ->whereIn('id', $this->platformUserIds())
            ->with('roles')
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', '%'.$this->escape($term).'%')
                ->orWhere('email', 'like', '%'.$this->escape($term).'%')))
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($filters['role'] ?? null, fn (Builder $q, string $role) => $q->whereIn('id', DB::table(config('permission.table_names.model_has_roles'))
                ->join('roles', 'roles.id', '=', config('permission.table_names.model_has_roles').'.role_id')
                ->where('roles.name', $role)
                ->where(config('permission.table_names.model_has_roles').'.'.config('permission.column_names.team_foreign_key'), config('access.platform_team_id'))
                ->select('model_id')))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString();
    }

    /** Resolves a platform administrator by id; any other account is "not found" so school users cannot be probed. */
    public function find(int|string $id): User
    {
        return User::query()->whereIn('id', $this->platformUserIds())->with('roles')->findOrFail($id);
    }

    /**
     * Creates the account (or reuses an existing global one) and gives it a platform role. A new account gets an
     * unusable random password and a password-reset email, so the administrator chooses their own.
     */
    public function create(User $actor, string $name, string $email, PlatformRole $role): User
    {
        Gate::forUser($actor)->authorize('createPlatformUser', User::class);

        $email = strtolower(trim($email));

        return $this->context->runAsPlatform(function () use ($actor, $name, $email, $role): User {
            $existing = User::query()->where('email', $email)->first();

            $user = DB::transaction(function () use ($actor, $name, $email, $role, $existing): User {
                $user = $existing;

                if ($user === null) {
                    $user = (new User)->forceFill([
                        'name' => $name,
                        'email' => $email,
                        'password' => Hash::make(Str::random(48)),
                        'status' => UserStatus::Active,
                        'email_verified_at' => now(),
                    ]);
                    $user->save();
                }

                $this->roles->assign($actor, $user, $role);
                $this->audit->record($existing ? 'platform.user.access_granted' : 'platform.user.created', $user, ['role' => $role->value], null, $actor);

                return $user;
            });

            if ($existing === null) {
                Password::sendResetLink(['email' => $email]);
            }

            return $user;
        });
    }

    public function setStatus(User $actor, User $target, UserStatus $status): User
    {
        Gate::forUser($actor)->authorize('manageAccount', $target);

        $this->context->runAsPlatform(function () use ($actor, $target, $status): void {
            if ($target->status === $status) {
                return;
            }

            $target->forceFill([
                'status' => $status,
                'suspended_at' => $status === UserStatus::Suspended ? now() : null,
            ])->save();

            $this->audit->record($status === UserStatus::Suspended ? 'platform.user.suspended' : 'platform.user.reactivated', $target, [], null, $actor);
        });

        return $target;
    }

    public function assignRole(User $actor, User $target, PlatformRole $role): void
    {
        Gate::forUser($actor)->authorize('assignPlatformRole', $target);

        $this->roles->assign($actor, $target, $role);
    }

    public function removeRole(User $actor, User $target, PlatformRole $role): void
    {
        Gate::forUser($actor)->authorize('assignPlatformRole', $target);

        if ($this->context->runAsPlatform(fn () => $target->roles()->count()) <= 1) {
            throw ValidationException::withMessages(['role' => 'A platform administrator must keep at least one role. Suspend the account instead.']);
        }

        $this->roles->remove($actor, $target, $role);
    }

    /**
     * @return LengthAwarePaginator<PlatformAuditLog>
     */
    public function activityFor(User $target, int $perPage = 10): LengthAwarePaginator
    {
        return PlatformAuditLog::query()
            ->with(['actor', 'school'])
            ->where(fn (Builder $q) => $q
                ->where('user_id', $target->getKey())
                ->orWhere(fn (Builder $q) => $q->where('auditable_type', $target->getMorphClass())->where('auditable_id', $target->getKey())))
            ->latest('id')
            ->paginate($perPage, ['*'], 'activity_page');
    }

    private function escape(string $term): string
    {
        return str_replace(['%', '_'], ['\%', '\_'], $term);
    }
}
