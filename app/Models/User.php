<?php

namespace App\Models;

use App\Enums\UserStatus;
use App\Models\Access\SchoolMembership;
use App\Services\Authorization\SchoolMembershipService;
use App\Services\Tenancy\SchoolContext;
use BackedEnum;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\Traits\HasRoles;

/**
 * A global person account. School access comes from SchoolMembership; roles and permissions are assigned per
 * school (Spatie team = school id) or for the platform (team id from config('access.platform_team_id')).
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    use HasRoles {
        hasPermissionTo as protected spatieHasPermissionTo;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
            'suspended_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(SchoolMembership::class);
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /**
     * Every permission check (Gate, can(), middleware) ends up here. It is only true when the account is active
     * and the permission applies to the current context: a school permission needs an active membership of the
     * current school, a platform permission only counts on the platform, and nothing is granted without a context.
     *
     * @param  string|int|BackedEnum|PermissionContract  $permission
     * @param  string|null  $guardName
     */
    public function hasPermissionTo($permission, $guardName = null): bool
    {
        if (! $this->appliesInCurrentContext($permission)) {
            return false;
        }

        return $this->spatieHasPermissionTo($permission, $guardName);
    }

    private function appliesInCurrentContext(mixed $permission): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        $name = match (true) {
            $permission instanceof BackedEnum => (string) $permission->value,
            $permission instanceof PermissionContract => $permission->name,
            is_string($permission) => $permission,
            default => null,
        };
        $isPlatformPermission = $name !== null && str_starts_with($name, 'platform.');
        $context = app(SchoolContext::class);

        if ($context->hasSchool()) {
            return ! $isPlatformPermission && app(SchoolMembershipService::class)->grantsAccess($this);
        }

        if ($context->isPlatform()) {
            return $name === null || $isPlatformPermission;
        }

        return false;
    }

    /** @var array<string, int|string|null> the permission team each loaded roles/permissions relation was read for */
    private array $permissionTeamOf = [];

    /**
     * Spatie reads `roles` and `permissions` for the current team and keeps them on the model. Remember that team, so
     * the same User object never reuses one school's roles in another school or on the platform.
     */
    public function setRelation($relation, $value)
    {
        if ($relation === 'roles' || $relation === 'permissions') {
            $this->permissionTeamOf[$relation] = getPermissionsTeamId();
        }

        return parent::setRelation($relation, $value);
    }

    /** Roles and permissions read for another team count as not loaded, so Spatie reads them again. */
    public function relationLoaded($key)
    {
        if (($key === 'roles' || $key === 'permissions') && parent::relationLoaded($key)) {
            return array_key_exists($key, $this->permissionTeamOf) && $this->permissionTeamOf[$key] === getPermissionsTeamId();
        }

        return parent::relationLoaded($key);
    }

    /** Reads stale roles or permissions again explicitly; it is a change of team, not a lazy load to report. */
    public function getRelationValue($key)
    {
        if (($key === 'roles' || $key === 'permissions') && parent::relationLoaded($key) && ! $this->relationLoaded($key)) {
            $this->load($key);
        }

        return parent::getRelationValue($key);
    }
}
