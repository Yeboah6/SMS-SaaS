<?php

namespace App\Services\People;

use App\Enums\Permission;
use App\Models\People\StaffIdentity;
use App\Models\People\StaffMember;
use App\Models\User;
use App\Notifications\People\StaffIdentityChanged;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Internal staff identities such as john.mensah@brightfutureacademy.school.
 *
 * An identity is a unique identifier inside the platform. It is NOT an email inbox: no mailbox is created and the
 * address cannot receive email. Identities are unique across the whole platform (database enforced) and are never
 * reused: a retired identity stays reserved for the person it was given to. Duplicate names get a number
 * (john.mensah, john.mensah2, ...); concurrent requests for the same name are resolved by the unique index.
 */
class StaffIdentityService
{
    use AuthorizesActions;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly PeopleSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The school's identity namespace: its own setting, or "<school slug>.<configured suffix>". The slug is kept whole
     * (hyphens included) because slugs are unique, so no two schools share a default namespace.
     */
    public function domain(): string
    {
        $custom = $this->settings->get('identity_domain');

        if (is_string($custom) && $custom !== '') {
            return $custom;
        }

        $school = $this->context->schoolOrFail();
        $label = Str::slug((string) $school->slug) ?: 'school'.$school->getKey();

        return $label.'.'.trim((string) config('people.identity.suffix'), '.');
    }

    public function localPart(StaffMember $staff): string
    {
        $clean = fn (?string $value): string => preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii((string) $value))) ?? '';
        $local = implode('.', array_filter([$clean($staff->first_name), $clean($staff->last_name)]));

        return $local !== '' ? substr($local, 0, 60) : 'staff';
    }

    /** Gives the staff member a new identity. Callers hold the right permission (creation, or regenerate()). */
    public function assign(StaffMember $staff, ?User $actor, string $reason = 'Assigned on creation'): StaffIdentity
    {
        $local = $this->localPart($staff);
        $domain = $this->domain();

        for ($attempt = 1; $attempt <= (int) config('people.identity.max_attempts'); $attempt++) {
            $candidate = ($attempt === 1 ? $local : $local.$attempt).'@'.$domain;

            // Identities are unique platform-wide, so this existence check is not limited to the current school.
            if (DB::table('staff_identities')->where('identity', $candidate)->exists()) {
                continue;
            }

            try {
                return DB::transaction(function () use ($staff, $actor, $reason, $candidate) {
                    $identity = (new StaffIdentity)->forceFill([
                        'staff_member_id' => $staff->getKey(),
                        'identity' => $candidate,
                        'status' => StaffIdentity::ACTIVE,
                        'assigned_at' => now(),
                        'reason' => $reason,
                        'assigned_by' => $actor?->getKey(),
                    ]);
                    $identity->save();
                    $staff->forceFill(['internal_identity' => $candidate])->save();

                    return $identity;
                });
            } catch (UniqueConstraintViolationException) {
                // Taken by a concurrent request between the check and the insert: try the next number.
            }
        }

        throw ValidationException::withMessages(['identity' => 'No free internal identity was found for this name.']);
    }

    /** Gives an identity to someone who has none (non-teaching staff get one only on request). Audited. */
    public function assignOnRequest(User $actor, StaffMember $staff): StaffIdentity
    {
        $this->authorize($actor, Permission::TeachersManageIdentity, 'You do not have permission to change internal identities.');

        return DB::transaction(function () use ($actor, $staff) {
            $staff = StaffMember::query()->whereKey($staff->getKey())->lockForUpdate()->firstOrFail();

            if ($staff->internal_identity !== null) {
                throw ValidationException::withMessages(['identity' => 'This person already has an internal identity.']);
            }

            $identity = $this->assign($staff, $actor, 'Assigned on request');
            $this->audit->record('staff.identity_assigned', $staff, ['identity' => $identity->identity], actor: $actor);

            return $identity;
        });
    }

    /**
     * Retires the current identity (kept, never reused) and assigns a new one, e.g. after a change of name.
     * Requires teachers.manage_identity; audited with both identities; the person is told if they have an account.
     */
    public function regenerate(User $actor, StaffMember $staff, string $reason): StaffIdentity
    {
        $this->authorize($actor, Permission::TeachersManageIdentity, 'You do not have permission to change internal identities.');

        $identity = DB::transaction(function () use ($actor, $staff, $reason) {
            $staff = StaffMember::query()->whereKey($staff->getKey())->lockForUpdate()->firstOrFail();
            $previous = $staff->internal_identity;

            StaffIdentity::query()->where('staff_member_id', $staff->getKey())->where('status', StaffIdentity::ACTIVE)
                ->update(['status' => StaffIdentity::RETIRED, 'retired_at' => now(), 'reason' => $reason, 'updated_at' => now()]);
            $staff->forceFill(['internal_identity' => null])->save();

            $identity = $this->assign($staff, $actor, $reason);

            $this->audit->record('staff.identity_regenerated', $staff, ['from' => $previous, 'to' => $identity->identity, 'reason' => $reason], actor: $actor);

            return $identity;
        });

        $staff->refresh()->user?->notify(new StaffIdentityChanged($this->context->schoolOrFail()->name, $identity->identity, $this->context->idOrFail()));

        return $identity;
    }

    /** Retires the identity when the record is deleted; it stays reserved. */
    public function retire(StaffMember $staff, string $reason): void
    {
        StaffIdentity::query()->where('staff_member_id', $staff->getKey())->where('status', StaffIdentity::ACTIVE)
            ->update(['status' => StaffIdentity::RETIRED, 'retired_at' => now(), 'reason' => $reason, 'updated_at' => now()]);
    }

    /**
     * Lines for invitation emails and notices, stating plainly that the identity is not a mailbox.
     *
     * @return list<string>
     */
    public static function explanation(string $identity): array
    {
        return [
            "Your internal school identity is {$identity}.",
            'This identity identifies you inside the school system. It is not an email address: it cannot receive email, and all messages continue to go to the address this email was sent to.',
        ];
    }
}
