<?php

namespace App\Services\Authorization;

use App\Enums\Permission;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;

/**
 * What the frontend may know about the current user's access. For display only: the backend enforces everything.
 * Only the permissions the user actually has are listed, never the whole catalogue.
 */
class AccessSummary
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly SchoolMembershipService $memberships,
        private readonly PlatformAccess $platform,
    ) {}

    /**
     * @return array{context: string, isPlatformUser: bool, roles: array<int, string>, permissions: array<int, string>, membership: array<string, mixed>|null}
     */
    public function for(?User $user): array
    {
        $empty = ['context' => $this->context->hasSchool() ? 'school' : 'platform', 'isPlatformUser' => false, 'roles' => [], 'permissions' => [], 'membership' => null];

        if ($user === null || ! $user->isActive()) {
            return $empty;
        }

        if ($this->context->hasSchool()) {
            $membership = $this->memberships->activeFor($user);

            if ($membership === null) {
                return $empty;
            }

            return [
                ...$empty,
                'roles' => $user->getRoleNames()->sort()->values()->all(),
                'permissions' => $this->permissionNames($user, false),
                'membership' => [
                    'publicId' => $membership->public_id,
                    'status' => $membership->status->value,
                    'joinedAt' => $membership->joined_at?->toIso8601String(),
                ],
            ];
        }

        if ($this->context->isPlatform() && $this->platform->hasAnyPlatformPermission($user)) {
            return [
                ...$empty,
                'isPlatformUser' => true,
                'roles' => $user->getRoleNames()->sort()->values()->all(),
                'permissions' => $this->permissionNames($user, true),
            ];
        }

        return $empty;
    }

    /**
     * @return array<int, string>
     */
    private function permissionNames(User $user, bool $platform): array
    {
        return $user->getAllPermissions()
            ->pluck('name')
            ->filter(fn (string $name): bool => str_starts_with($name, 'platform.') === $platform)
            ->sort()
            ->values()
            ->all();
    }
}
