<?php

namespace App\Services\Authorization;

use App\Enums\Communication\TemplateKey;
use App\Enums\InvitationPurpose;
use App\Enums\InvitationStatus;
use App\Enums\MembershipStatus;
use App\Enums\Permission;
use App\Enums\SchoolRole;
use App\Enums\UserStatus;
use App\Events\InvitationAccepted;
use App\Exceptions\Access\InvitationException;
use App\Models\Access\SchoolInvitation;
use App\Models\People\Guardian;
use App\Models\People\Student;
use App\Models\Platform\School;
use App\Models\User;
use App\Notifications\SchoolInvitationNotification;
use App\Services\Audit\AuditLogger;
use App\Services\Communication\CommunicationTemplates;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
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
        private readonly RoleAssignmentPolicy $policy,
        private readonly CommunicationTemplates $templates,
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

        // Phase 12: the school's staff invitation wording (Communication → Templates) opens the email.
        $message = $this->templates->render(TemplateKey::StaffInvitation, ['school_name' => $school->name, 'role_name' => $role->name]);

        return $this->issue($school, $inviter, $email, $role, $baseUrl, $details, intro: CommunicationTemplates::lines($message['body']), subject: $message['subject']);
    }

    /**
     * Phase 12. Invites a guardian to the parent portal, or a student to the student portal, at the email address on
     * the school's record (never one typed for the occasion). Accepting the emailed link proves the person controls that
     * address; only then is the account linked to the record (and given the Parent or Student role, which carries
     * portal.access only). The link to children stays the school's guardian relationships: nothing here changes them.
     * Needs users.manage and, for guardians, parents.manage_relationships; for students, students.update.
     *
     * @return array{0: SchoolInvitation, 1: string}
     */
    public function invitePortal(User $inviter, Guardian|Student $record, string $baseUrl): array
    {
        $school = $this->context->schoolOrFail();
        $guardian = $record instanceof Guardian;
        $needed = $guardian ? Permission::ParentsManageRelationships : Permission::StudentsUpdate;

        if (! $inviter->hasPermissionTo(Permission::UsersManage->value) || ! $inviter->hasPermissionTo($needed->value)) {
            throw new AuthorizationException('You do not have permission to give portal access.');
        }

        if ($record->user_id !== null) {
            throw new InvitationException(InvitationException::INVALID, 'This record already has a portal account.');
        }

        $email = strtolower(trim((string) $record->email));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvitationException(InvitationException::INVALID, 'Add a valid email address to the record first. The invitation is sent to the address on the record.');
        }

        if ($guardian) {
            $children = $record->students()->orderBy('first_name')->get(['students.id', 'first_name', 'middle_name', 'last_name']);

            if ($children->isEmpty()) {
                throw new InvitationException(InvitationException::INVALID, 'Link the guardian to a student before giving portal access.');
            }

            $message = $this->templates->render(TemplateKey::ParentInvitation, [
                'school_name' => $school->name,
                'guardian_name' => $record->full_name,
                'student_names' => $children->map(fn (Student $s) => $s->full_name)->join(', ', ' and '),
            ]);
        } else {
            if (! $record->status->isEnrolled()) {
                throw new InvitationException(InvitationException::INVALID, 'Only enrolled students can be given portal access.');
            }

            $message = $this->templates->render(TemplateKey::StudentInvitation, ['school_name' => $school->name, 'student_name' => $record->full_name]);
        }

        $role = Role::query()->where('name', ($guardian ? SchoolRole::Parent : SchoolRole::Student)->value)
            ->where('guard_name', 'web')->where(config('permission.column_names.team_foreign_key'), $school->getKey())->first();

        if ($role === null) {
            throw new InvitationException(InvitationException::INVALID, 'The school\'s portal role is missing. Ask the platform administrator to synchronise the roles.');
        }

        $result = $this->issue($school, $inviter, $email, $role, $baseUrl, [],
            purpose: $guardian ? InvitationPurpose::GuardianPortal : InvitationPurpose::StudentPortal,
            record: $record, intro: CommunicationTemplates::lines($message['body']), subject: $message['subject']);

        $this->audit->record($guardian ? 'guardians.portal_invited' : 'students.portal_invited', $record, ['email' => $email], actor: $inviter);

        return $result;
    }

    /**
     * Phase 12. The portal access of a guardian or student record, for the record's page: whether an account is linked,
     * whether an invitation is pending, and whether the viewer may change it.
     *
     * @return array<string, mixed>
     */
    public function portalStatus(Guardian|Student $record, User $viewer): array
    {
        $guardian = $record instanceof Guardian;
        $needed = $guardian ? Permission::ParentsManageRelationships : Permission::StudentsUpdate;
        $account = $record->user_id ? User::query()->find($record->user_id, ['id', 'name', 'email']) : null;
        $pending = $account ? null : SchoolInvitation::query()->where('status', InvitationStatus::Pending->value)
            ->where($guardian ? 'guardian_id' : 'student_id', $record->getKey())->latest('id')->first();

        return [
            'linked' => $account !== null,
            'account' => $account ? ['name' => $account->name, 'email' => $account->email] : null,
            'pending' => $pending && ! $pending->isExpired() ? ['email' => $pending->email, 'expiresAt' => $pending->expires_at?->toIso8601String()] : null,
            'email' => $record->email,
            'canManage' => $viewer->hasPermissionTo(Permission::UsersManage->value) && $viewer->hasPermissionTo($needed->value),
        ];
    }

    /**
     * Phase 12. Removes a guardian's or student's portal access: the record forgets the account and the account loses
     * the Parent or Student role in this school. Other roles and the membership are left as they are.
     */
    public function unlinkPortal(User $actor, Guardian|Student $record): void
    {
        $school = $this->context->schoolOrFail();
        $guardian = $record instanceof Guardian;
        $needed = $guardian ? Permission::ParentsManageRelationships : Permission::StudentsUpdate;

        if (! $actor->hasPermissionTo(Permission::UsersManage->value) || ! $actor->hasPermissionTo($needed->value)) {
            throw new AuthorizationException('You do not have permission to remove portal access.');
        }

        $user = $record->user_id ? User::query()->find($record->user_id) : null;

        if ($user === null) {
            throw new InvitationException(InvitationException::INVALID, 'This record has no portal account.');
        }

        DB::transaction(function () use ($record, $user, $guardian, $school, $actor) {
            $record->forceFill(['user_id' => null])->save();

            SchoolInvitation::query()->where('status', InvitationStatus::Pending->value)
                ->where($guardian ? 'guardian_id' : 'student_id', $record->getKey())->get()
                ->each(fn (SchoolInvitation $old) => $this->markRevoked($old, $actor));

            $this->context->runAs($school, function () use ($user, $guardian) {
                $user->unsetRelation('roles');
                $user->removeRole(($guardian ? SchoolRole::Parent : SchoolRole::Student)->value);
            });

            $this->audit->record($guardian ? 'guardians.portal_unlinked' : 'students.portal_unlinked', $record, ['user_id' => $user->getKey()], actor: $actor);
        });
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
    private function issue(
        School $school,
        User $inviter,
        string $email,
        Role $role,
        string $baseUrl,
        array $details = [],
        InvitationPurpose $purpose = InvitationPurpose::Membership,
        Guardian|Student|null $record = null,
        array $intro = [],
        ?string $subject = null,
    ): array {
        $email = strtolower(trim($email));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvitationException(InvitationException::INVALID, 'Enter a valid email address.');
        }

        $existing = User::query()->where('email', $email)->first();
        $membership = $existing ? $this->memberships->current($existing) : null;

        // A member of staff can also be a parent: portal invitations add a portal role to an existing membership.
        if ($membership?->status === MembershipStatus::Active && ! $purpose->isPortal()) {
            throw new InvitationException(InvitationException::ALREADY_MEMBER, 'That person is already a member of this school.');
        }

        if ($membership?->status === MembershipStatus::Suspended) {
            throw new InvitationException(InvitationException::MEMBERSHIP_BLOCKED, 'That membership is suspended. Reinstate it instead of inviting again.');
        }

        $token = Str::random(64);

        $invitation = DB::transaction(function () use ($inviter, $email, $role, $token, $purpose, $record) {
            // A new invitation replaces the pending ones it would compete with: membership invitations to the same
            // address, or portal invitations for the same guardian or student record.
            SchoolInvitation::query()->where('status', InvitationStatus::Pending->value)
                ->when(
                    $purpose->isPortal(),
                    fn ($q) => $q->where('purpose', $purpose->value)->where($record instanceof Guardian ? 'guardian_id' : 'student_id', $record?->getKey()),
                    fn ($q) => $q->where('email', $email)->where('purpose', InvitationPurpose::Membership->value),
                )
                ->get()->each(fn (SchoolInvitation $old) => $this->markRevoked($old, $inviter));

            $invitation = (new SchoolInvitation)->forceFill([
                'invited_by' => $inviter->getKey(),
                'email' => $email,
                'token_hash' => SchoolInvitation::hashToken($token),
                'intended_role_id' => $role->getKey(),
                'purpose' => $purpose,
                'guardian_id' => $record instanceof Guardian ? $record->getKey() : null,
                'student_id' => $record instanceof Student ? $record->getKey() : null,
                'status' => InvitationStatus::Pending,
                'expires_at' => now()->addDays((int) config('access.invitations.ttl_days')),
            ]);
            $invitation->save();

            $this->audit->record('invitation.created', $invitation, ['email' => $email, 'role' => $role->name] + ($purpose->isPortal() ? ['purpose' => $purpose->value] : []), null, $inviter);

            return $invitation;
        });

        Notification::route('mail', $email)->notify(new SchoolInvitationNotification(
            $school->name,
            $role->name,
            rtrim($baseUrl, '/').'/invitations/'.$token,
            $invitation->expires_at,
            $details,
            $intro,
            $subject,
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

            $purpose = $invitation->purpose ?? InvitationPurpose::Membership;
            $membership = $this->memberships->current($user);

            if ($membership === null) {
                $membership = $this->memberships->invite($user, $invitation->inviter);
            } elseif ($membership->status === MembershipStatus::Revoked) {
                $membership = $this->memberships->invite($user, $invitation->inviter);
            } elseif ($membership->status === MembershipStatus::Active && ! $purpose->isPortal()) {
                throw new InvitationException(InvitationException::ALREADY_MEMBER);
            } elseif ($membership->status === MembershipStatus::Suspended) {
                throw new InvitationException(InvitationException::MEMBERSHIP_BLOCKED);
            }

            if ($purpose->isPortal()) {
                $this->linkPortalRecord($invitation, $user);
            }

            if ($membership->status !== MembershipStatus::Active) {
                $this->memberships->activate($membership, $user);
            }

            $this->context->runAs($school, function () use ($user, $role) {
                // Never trust a roles relation loaded under another school's team context (Phase 9.2).
                $user->unsetRelation('roles');
                $user->assignRole($role);
            });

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

    /**
     * Links the accepted portal invitation's guardian or student record to the account. The record must still carry
     * the invited address and must not be linked to anyone else; an account links to at most one guardian and one
     * student record per school.
     */
    private function linkPortalRecord(SchoolInvitation $invitation, User $user): void
    {
        $guardian = $invitation->purpose === InvitationPurpose::GuardianPortal;
        $record = $guardian
            ? Guardian::query()->whereKey($invitation->guardian_id)->lockForUpdate()->first()
            : Student::query()->whereKey($invitation->student_id)->lockForUpdate()->first();

        if ($record === null || strcasecmp(trim((string) $record->email), $invitation->email) !== 0) {
            throw new InvitationException(InvitationException::INVALID, 'The school\'s record has changed since this invitation was sent. Ask the school for a new invitation.');
        }

        if ($record->user_id !== null && (int) $record->user_id !== $user->getKey()) {
            throw new InvitationException(InvitationException::INVALID, 'This record is already linked to another account.');
        }

        if (! $guardian && ! $record->status->isEnrolled()) {
            throw new InvitationException(InvitationException::INVALID, 'This student is no longer enrolled. Ask the school for help.');
        }

        try {
            $record->forceFill(['user_id' => $user->getKey()])->save();
        } catch (UniqueConstraintViolationException) {
            throw new InvitationException(InvitationException::INVALID, $guardian
                ? 'Your account is already linked to another guardian record at this school. Ask the school for help.'
                : 'Your account is already linked to another student record at this school. Ask the school for help.');
        }

        $this->audit->record($guardian ? 'guardians.portal_linked' : 'students.portal_linked', $record, ['user_id' => $user->getKey()], actor: $user);
    }

    private function markRevoked(SchoolInvitation $invitation, User $actor): void
    {
        $invitation->forceFill(['status' => InvitationStatus::Revoked, 'revoked_at' => now()])->save();
        $this->audit->record('invitation.revoked', $invitation, ['email' => $invitation->email], null, $actor);
    }

    /** The inviter must be allowed to give out the role (RoleAssignmentPolicy). */
    private function assertAssignable(User $inviter, Role $role): void
    {
        if (! $this->policy->isSchoolRole($role)) {
            throw new AuthorizationException('That role does not belong to this school.');
        }

        if ($this->policy->missing($inviter, $role) !== []) {
            throw new AuthorizationException('You cannot invite someone to a role with more permissions than you have.');
        }
    }
}
