<?php

namespace App\Services\People;

use App\Enums\MembershipStatus;
use App\Enums\People\EmploymentStatus;
use App\Enums\People\StaffCategory;
use App\Enums\Permission;
use App\Exceptions\Access\InvitationException;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Academic\TeachingAssignment;
use App\Models\People\StaffMember;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\InvitationService;
use App\Services\Authorization\SchoolMembershipService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Teachers and general staff share one record type; the category (teaching / non-teaching) is fixed at creation.
 * Teachers always receive an internal identity; other staff only when asked. Creating a staff record never creates
 * a login account: an account is offered through the existing invitation flow and linked when it is accepted.
 */
class StaffService
{
    use AuthorizesActions;

    public function __construct(
        private readonly NumberingService $numbers,
        private readonly StaffIdentityService $identities,
        private readonly InvitationService $invitations,
        private readonly SchoolMembershipService $memberships,
        private readonly AuditLogger $audit,
    ) {}

    public static function permission(StaffCategory $category, string $action): Permission
    {
        return Permission::from(($category === StaffCategory::Teaching ? 'teachers.' : 'staff.').$action);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, StaffCategory $category, array $data, bool $withIdentity = false): StaffMember
    {
        $this->authorize($actor, self::permission($category, 'create'));

        return DB::transaction(function () use ($actor, $category, $data, $withIdentity) {
            $typed = trim((string) ($data['staff_number'] ?? ''));
            $staff = new StaffMember($data);
            $staff->forceFill([
                'category' => $category,
                'staff_number' => $typed !== '' ? $this->numbers->acceptStaffNumber($typed) : $this->numbers->nextStaffNumber(),
                'employment_status' => EmploymentStatus::Active,
                'status_changed_at' => now(),
                'created_by' => $actor->getKey(),
            ]);

            try {
                $staff->save();
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['staff_number' => 'This staff ID is already in use.']);
            }

            if ($category === StaffCategory::Teaching || $withIdentity) {
                $this->identities->assign($staff, $actor);
            }

            $this->audit->record($category === StaffCategory::Teaching ? 'teachers.created' : 'staff.created', $staff, [
                'staff_number' => $staff->staff_number,
                'identity' => $staff->internal_identity,
            ], actor: $actor);

            return $staff;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, StaffMember $staff, array $data): StaffMember
    {
        $this->authorize($actor, self::permission($staff->category, 'update'));

        return DB::transaction(function () use ($actor, $staff, $data) {
            $number = trim((string) ($data['staff_number'] ?? ''));
            $staff->fill($data);

            if ($number !== '' && $number !== $staff->staff_number) {
                $staff->staff_number = $this->numbers->acceptStaffNumber($number, $staff);
            }

            $changed = array_keys($staff->getDirty());

            try {
                $staff->save();
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['staff_number' => 'This staff ID is already in use.']);
            }

            if ($changed !== []) {
                $this->audit->record($staff->isTeacher() ? 'teachers.updated' : 'staff.updated', $staff, ['fields' => $changed], actor: $actor);
            }

            return $staff;
        });
    }

    /**
     * Records a change of employment status. The person's account is left alone unless $suspendAccount is set, which
     * needs users.manage and goes through the existing membership rules (no self-suspension, no outranking).
     */
    public function changeEmployment(User $actor, StaffMember $staff, EmploymentStatus $status, string $reason, bool $suspendAccount = false): StaffMember
    {
        $this->authorize($actor, self::permission($staff->category, 'update'));

        if ($status === $staff->employment_status) {
            throw ValidationException::withMessages(['employment_status' => 'The staff member already has this status.']);
        }

        if ($suspendAccount) {
            $this->authorize($actor, Permission::UsersManage, 'You do not have permission to suspend accounts.');
        }

        return DB::transaction(function () use ($actor, $staff, $status, $reason, $suspendAccount) {
            $from = $staff->employment_status;
            $staff->forceFill(['employment_status' => $status, 'status_changed_at' => now()])->save();

            $membership = $suspendAccount && $staff->user ? $this->memberships->current($staff->user) : null;

            if ($membership !== null && $membership->status === MembershipStatus::Active) {
                $this->memberships->suspend($membership, $actor, $reason);
            }

            $this->audit->record('staff.employment_status_changed', $staff, [
                'from' => $from->value,
                'to' => $status->value,
                'reason' => $reason,
                'account_suspended' => $membership !== null,
            ], actor: $actor);

            return $staff;
        });
    }

    /**
     * Invites the staff member to create (or connect) an account through the existing invitation flow. The email goes
     * to their real address; the internal identity is included for information only. On acceptance the account is
     * linked to this record (LinkStaffAccount).
     */
    public function invite(User $actor, StaffMember $staff, string $email, Role $role, string $baseUrl): void
    {
        $this->authorize($actor, self::permission($staff->category, 'update'));

        if ($staff->user_id !== null) {
            throw ValidationException::withMessages(['email' => 'This staff member already has an account.']);
        }

        try {
            [$invitation] = $this->invitations->create($actor, $email, $role, $baseUrl, $staff->internal_identity ? StaffIdentityService::explanation($staff->internal_identity) : []);
        } catch (InvitationException $e) {
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        }

        $staff->forceFill(['invitation_id' => $invitation->getKey()])->save();
        $this->audit->record('staff.invited', $staff, ['email' => strtolower(trim($email)), 'role' => $role->name], actor: $actor);
    }

    /**
     * Soft deletes a staff record that holds no class responsibilities. The identity is retired and stays reserved.
     * Staff who leave should normally get an employment status instead, which keeps them in the records.
     */
    public function delete(User $actor, StaffMember $staff, string $reason): void
    {
        $this->authorize($actor, self::permission($staff->category, 'delete'));

        $responsible = SchoolClass::query()->where('class_teacher_id', $staff->getKey())->exists()
            || ClassStream::query()->where('class_teacher_id', $staff->getKey())->exists()
            || TeachingAssignment::query()->where('staff_member_id', $staff->getKey())->exists();

        if ($responsible) {
            throw ValidationException::withMessages(['staff' => 'Reassign this person\'s classes and subjects before deleting the record.']);
        }

        DB::transaction(function () use ($actor, $staff, $reason) {
            $this->identities->retire($staff, 'Staff record deleted');
            $staff->delete();
            $this->audit->record($staff->isTeacher() ? 'teachers.deleted' : 'staff.deleted', $staff, ['staff_number' => $staff->staff_number, 'reason' => $reason], actor: $actor);
        });
    }

    /** Assigns a teacher to a class, optionally for one subject (current responsibilities, not a timetable). */
    public function assignTeaching(User $actor, StaffMember $staff, SchoolClass $class, ?Subject $subject): TeachingAssignment
    {
        $this->authorize($actor, Permission::TeachersUpdate);

        if (! $staff->isTeacher()) {
            throw ValidationException::withMessages(['school_class_id' => 'Only teaching staff can be given classes.']);
        }

        try {
            $assignment = (new TeachingAssignment)->forceFill([
                'staff_member_id' => $staff->getKey(),
                'school_class_id' => $class->getKey(),
                'subject_id' => $subject?->getKey(),
            ]);
            $assignment->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['school_class_id' => 'This assignment already exists.']);
        }

        $this->audit->record('teachers.assignment_added', $staff, ['class' => $class->name, 'subject' => $subject?->name], actor: $actor);

        return $assignment;
    }

    public function removeTeaching(User $actor, StaffMember $staff, TeachingAssignment $assignment): void
    {
        $this->authorize($actor, Permission::TeachersUpdate);
        abort_unless((int) $assignment->staff_member_id === (int) $staff->getKey(), 404);

        $assignment->delete();
        $this->audit->record('teachers.assignment_removed', $staff, ['class_id' => $assignment->school_class_id, 'subject_id' => $assignment->subject_id], actor: $actor);
    }
}
