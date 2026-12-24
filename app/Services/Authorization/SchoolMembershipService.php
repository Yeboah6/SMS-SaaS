<?php

namespace App\Services\Authorization;

use App\Enums\MembershipStatus;
use App\Exceptions\Access\InvalidMembershipTransitionException;
use App\Models\Access\SchoolMembership;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/**
 * Everything about who belongs to which school. Registered as a scoped service: its per-request memo of the
 * current membership never outlives a request.
 */
class SchoolMembershipService
{
    /** @var array<int, SchoolMembership|null> */
    private array $current = [];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AuditLogger $audit,
        private readonly RoleAssignmentPolicy $policy,
    ) {}

    /** The user's membership in the school of the current context (any status), or null. */
    public function current(User $user): ?SchoolMembership
    {
        if (! $this->context->hasSchool()) {
            return null;
        }

        $key = $user->getKey().':'.$this->context->id();

        return $this->current[$key] ??= SchoolMembership::query()->where('user_id', $user->getKey())->first();
    }

    /** The membership only when it grants access to the current school. */
    public function activeFor(User $user): ?SchoolMembership
    {
        $membership = $user->isActive() ? $this->current($user) : null;

        return $membership?->grantsAccess() ? $membership : null;
    }

    public function grantsAccess(User $user): bool
    {
        return $this->activeFor($user) !== null;
    }

    /**
     * Schools the user can enter right now (active membership, school available), across all schools.
     *
     * @return Collection<int, School>
     */
    public function schoolsFor(User $user): Collection
    {
        return $this->context->runAsPlatform(function () use ($user) {
            $ids = SchoolMembership::query()->where('user_id', $user->getKey())->active()->pluck('school_id');

            return School::query()->whereIn('id', $ids)->orderBy('name')->get();
        });
    }

    /** Creates a membership in the `invited` state for the current school, or re-invites a revoked one. */
    public function invite(User $user, ?User $invitedBy = null): SchoolMembership
    {
        $school = $this->context->schoolOrFail();
        $membership = SchoolMembership::query()->where('user_id', $user->getKey())->first();

        if ($membership === null) {
            $membership = (new SchoolMembership)->forceFill([
                'user_id' => $user->getKey(),
                'status' => MembershipStatus::Invited,
                'invited_at' => now(),
                'invited_by' => $invitedBy?->getKey(),
            ]);
            $membership->save();
            $this->audit->record('membership.invited', $membership, ['user_id' => $user->getKey()], $school);
            $this->forget();

            return $membership;
        }

        return $this->transition($membership, MembershipStatus::Invited, 'membership.reinvited', $invitedBy);
    }

    public function activate(SchoolMembership $membership, ?User $actor = null): SchoolMembership
    {
        return $this->transition($membership, MembershipStatus::Active, 'membership.activated', $actor);
    }

    public function suspend(SchoolMembership $membership, User $actor, ?string $reason = null): SchoolMembership
    {
        $this->assertNotSelf($membership, $actor);
        $this->assertOutranks($actor, $membership);

        return $this->transition($membership, MembershipStatus::Suspended, 'membership.suspended', $actor, ['reason' => $reason]);
    }

    public function reinstate(SchoolMembership $membership, User $actor): SchoolMembership
    {
        $this->assertOutranks($actor, $membership);

        return $this->transition($membership, MembershipStatus::Active, 'membership.reinstated', $actor);
    }

    /** Ends the membership and removes the person's roles in this school. The row is kept as history. */
    public function revoke(SchoolMembership $membership, User $actor, ?string $reason = null): SchoolMembership
    {
        $this->assertNotSelf($membership, $actor);
        $this->assertOutranks($actor, $membership);

        $revoked = $this->transition($membership, MembershipStatus::Revoked, 'membership.revoked', $actor, ['reason' => $reason]);
        $this->context->runAs($membership->school, fn () => $membership->user->syncRoles([]));

        return $revoked;
    }

    /**
     * In a school, an actor cannot suspend, reinstate or revoke someone whose access they could not have given
     * (RoleAssignmentPolicy::canManage): nobody acts on a member with more permissions than they have, apart from the
     * teaching roles that holders of roles.assign_teaching give out.
     */
    private function assertOutranks(User $actor, SchoolMembership $membership): void
    {
        if (! $this->context->hasSchool()) {
            return;
        }

        if (! $this->policy->canManage($actor, $membership->user)) {
            throw new AuthorizationException('You cannot change the access of someone with more permissions than you.');
        }
    }

    private function assertNotSelf(SchoolMembership $membership, User $actor): void
    {
        if ($membership->user_id === $actor->getKey()) {
            throw new AuthorizationException('You cannot change your own membership.');
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function transition(SchoolMembership $membership, MembershipStatus $to, string $action, ?User $actor, array $metadata = []): SchoolMembership
    {
        $from = $membership->status;

        if (! $from->canTransitionTo($to)) {
            throw InvalidMembershipTransitionException::between($from, $to);
        }

        $membership->status = $to;

        match ($to) {
            MembershipStatus::Invited => $membership->forceFill(['invited_at' => now(), 'revoked_at' => null, 'suspended_at' => null, 'invited_by' => $actor?->getKey()]),
            MembershipStatus::Active => $membership->forceFill(['joined_at' => $membership->joined_at ?? now(), 'suspended_at' => null]),
            MembershipStatus::Suspended => $membership->forceFill(['suspended_at' => now()]),
            MembershipStatus::Revoked => $membership->forceFill(['revoked_at' => now()]),
        };

        $membership->save();
        $this->audit->record($action, $membership, ['from' => $from->value, 'to' => $to->value, 'user_id' => $membership->user_id] + $metadata, null, $actor);
        $this->forget();

        return $membership;
    }

    /** Drops the per-request memo. Called at the start and end of every request. */
    public function flush(): void
    {
        $this->current = [];
    }

    private function forget(): void
    {
        $this->current = [];
    }
}
