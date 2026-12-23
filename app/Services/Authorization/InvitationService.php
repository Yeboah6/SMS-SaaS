<?php

namespace App\Services\Authorization;

use App\Enums\InvitationStatus;
use App\Enums\MembershipStatus;
use App\Enums\Permission;
use App\Enums\UserStatus;
use App\Events\InvitationAccepted;
use App\Exceptions\Access\InvitationException;
use App\Models\Access\SchoolInvitation;
use App\Models\Platform\School;
use App\Models\User;
use App\Notifications\SchoolInvitationNotification;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class InvitationService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly SchoolMembershipService $memberships,
        private readonly RoleManagementService $roles,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Creates an invitation for the current school and emails the link. Only the token's hash is stored.
     *
     * @param  list<string>  $details  extra lines for the email, e.g. a staff member's internal school identity
     * @return array{0: SchoolInvitation, 1: string} the invitation and the raw token (shown once, never stored)
     */
    public function create(User $inviter, string $email, Role $role, string $baseUrl, array $details = []): array
    {
        $school = $this->context->schoolOrFail();

        if (! $inviter->hasPermissionTo(Permission::UsersManage->value)) {
            throw new AuthorizationException('You do not have permission to invite people.');
        }

        $this->assertAssignable($inviter, $role);

        return $this->issue($school, $inviter, $email, $role, $baseUrl, $details);
    }

    /**
     * A platform administrator (platform.schools.manage) invites a school's administrator, for example the first
     * administrator of a school created by the platform. Same invitation, link and acceptance as any other: the person
     * must accept it (signing in first if the account exists) before they get any access to the school.
     *
     * @return array{0: SchoolInvitation, 1: string}
     */
    public function inviteForSchool(User $actor, School $school, string $email, Role $role, string $baseUrl): array
    {
        if (! $this->context->isPlatform() || ! $actor->hasPermissionTo(Permission::PlatformSchoolsManage->value)) {
            throw new AuthorizationException('You do not have permission to invite school administrators.');
        }

        if ((int) $role->getAttribute(config('permission.column_names.team_foreign_key')) !== $school->getKey()) {
            throw new AuthorizationException('That role does not belong to this school.');
        }

        $result = $this->context->runAs($school, fn () => $this->issue($school, $actor, $email, $role, $baseUrl));

        $this->audit->record('platform.school.administrator_invited', $school, ['email' => strtolower(trim($email)), 'role' => $role->name], $school, $actor);

        return $result;
    }

    /**
     * @return array{0: SchoolInvitation, 1: string}
     */
    private function issue(School $school, User $inviter, string $email, Role $role, string $baseUrl, array $details = []): array
    {
        $email = strtolower(trim($email));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvitationException(InvitationException::INVALID, 'Enter a valid email address.');
        }

        $existing = User::query()->where('email', $email)->first();
        $membership = $existing ? $this->memberships->current($existing) : null;

        if ($membership?->status === MembershipStatus::Active) {
            throw new InvitationException(InvitationException::ALREADY_MEMBER, 'That person is already a member of this school.');
        }

        if ($membership?->status === MembershipStatus::Suspended) {
            throw new InvitationException(InvitationException::MEMBERSHIP_BLOCKED, 'That membership is suspended. Reinstate it instead of inviting again.');
        }

        $token = Str::random(64);

        $invitation = DB::transaction(function () use ($inviter, $email, $role, $token) {
            SchoolInvitation::query()->where('email', $email)->where('status', InvitationStatus::Pending->value)
                ->get()->each(fn (SchoolInvitation $old) => $this->markRevoked($old, $inviter));

            $invitation = (new SchoolInvitation)->forceFill([
                'invited_by' => $inviter->getKey(),
                'email' => $email,
                'token_hash' => SchoolInvitation::hashToken($token),
                'intended_role_id' => $role->getKey(),
                'status' => InvitationStatus::Pending,
                'expires_at' => now()->addDays((int) config('access.invitations.ttl_days')),
            ]);
            $invitation->save();

            $this->audit->record('invitation.created', $invitation, ['email' => $email, 'role' => $role->name], null, $inviter);

            return $invitation;
        });

        Notification::route('mail', $email)->notify(new SchoolInvitationNotification(
            $school->name,
            $role->name,
            rtrim($baseUrl, '/').'/invitations/'.$token,
            $invitation->expires_at,
            $details,
        ));

        return [$invitation, $token];
    }

    public function revoke(User $actor, SchoolInvitation $invitation): void
    {
        $this->context->schoolOrFail();

        if (! $actor->hasPermissionTo(Permission::UsersManage->value)) {
            throw new AuthorizationException('You do not have permission to revoke invitations.');
        }

        if ($invitation->status !== InvitationStatus::Pending) {
            throw new InvitationException(InvitationException::INVALID, 'Only pending invitations can be revoked.');
        }

        $this->markRevoked($invitation, $actor);
    }

    /** Looks a token up inside the current school only. */
    public function find(string $token): ?SchoolInvitation
    {
        return SchoolInvitation::query()->where('token_hash', SchoolInvitation::hashToken($token))->first();
    }

    /**
     * Accepts an invitation: finds or creates the global account, creates or revives the membership, assigns the
     * intended role and closes the invitation, atomically. The invitation row is locked so a token cannot be used twice.
     *
     * @param  array{name?: string, password?: string}  $registration  needed only when no account exists yet
     */
    public function accept(string $token, ?User $authenticated, array $registration = []): User
    {
        $school = $this->context->schoolOrFail();

        return DB::transaction(function () use ($token, $authenticated, $registration, $school): User {
            $invitation = SchoolInvitation::query()
                ->where('token_hash', SchoolInvitation::hashToken($token))
                ->lockForUpdate()
                ->first();

            if ($invitation === null) {
                throw new InvitationException(InvitationException::INVALID);
            }

            match (true) {
                $invitation->status === InvitationStatus::Accepted => throw new InvitationException(InvitationException::ACCEPTED),
                $invitation->status === InvitationStatus::Revoked => throw new InvitationException(InvitationException::REVOKED),
                $invitation->isExpired() => throw new InvitationException(InvitationException::EXPIRED),
                default => null,
            };

            $user = $this->resolveUser($invitation, $authenticated, $registration);

            $role = $invitation->intendedRole;

            if ($role === null || (int) $role->getAttribute(config('permission.column_names.team_foreign_key')) !== $school->getKey()) {
                throw new InvitationException(InvitationException::INVALID);
            }

            $membership = $this->memberships->current($user);

            if ($membership === null) {
                $membership = $this->memberships->invite($user, $invitation->inviter);
            } elseif ($membership->status === MembershipStatus::Revoked) {
                $membership = $this->memberships->invite($user, $invitation->inviter);
            } elseif ($membership->status === MembershipStatus::Active) {
                throw new InvitationException(InvitationException::ALREADY_MEMBER);
            } elseif ($membership->status === MembershipStatus::Suspended) {
                throw new InvitationException(InvitationException::MEMBERSHIP_BLOCKED);
            }

            $this->memberships->activate($membership, $user);
            $this->context->runAs($school, fn () => $user->assignRole($role));

            $invitation->forceFill([
                'status' => InvitationStatus::Accepted,
                'accepted_at' => now(),
                'accepted_by' => $user->getKey(),
            ])->save();

            $this->audit->record('invitation.accepted', $invitation, ['user_id' => $user->getKey(), 'role' => $role->name], null, $user);
            InvitationAccepted::dispatch($invitation, $user);

            return $user;
        });
    }

    /**
     * @param  array{name?: string, password?: string}  $registration
     */
    private function resolveUser(SchoolInvitation $invitation, ?User $authenticated, array $registration): User
    {
        if ($authenticated !== null) {
            if (strcasecmp($authenticated->email, $invitation->email) !== 0) {
                throw new InvitationException(InvitationException::EMAIL_MISMATCH, 'This invitation was sent to a different email address.');
            }

            $user = $authenticated;
        } else {
            $existing = User::query()->where('email', $invitation->email)->first();

            if ($existing !== null) {
                throw new InvitationException(InvitationException::LOGIN_REQUIRED, 'Sign in to accept this invitation.');
            }

            if (empty($registration['name']) || empty($registration['password'])) {
                throw new InvitationException(InvitationException::INVALID, 'Create your account to accept this invitation.');
            }

            // Receiving the link proves control of the address, so the email counts as verified.
            $user = (new User)->forceFill([
                'name' => $registration['name'],
                'email' => $invitation->email,
                'password' => $registration['password'],
                'status' => UserStatus::Active,
                'email_verified_at' => now(),
            ]);
            $user->save();
        }

        if (! $user->isActive()) {
            throw new InvitationException(InvitationException::MEMBERSHIP_BLOCKED, 'This account cannot accept invitations.');
        }

        return $user;
    }

    private function markRevoked(SchoolInvitation $invitation, User $actor): void
    {
        $invitation->forceFill(['status' => InvitationStatus::Revoked, 'revoked_at' => now()])->save();
        $this->audit->record('invitation.revoked', $invitation, ['email' => $invitation->email], null, $actor);
    }

    private function assertAssignable(User $inviter, Role $role): void
    {
        if ((int) $role->getAttribute(config('permission.column_names.team_foreign_key')) !== $this->context->idOrFail()
            || $role->guard_name !== config('access.guard')) {
            throw new AuthorizationException('That role does not belong to this school.');
        }

        foreach ($role->permissions->pluck('name') as $name) {
            if (! Permission::isBaseline($name) && ! $inviter->hasPermissionTo($name)) {
                throw new AuthorizationException('You cannot invite someone to a role with more permissions than you have.');
            }
        }
    }
}
