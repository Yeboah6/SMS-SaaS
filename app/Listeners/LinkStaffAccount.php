<?php

namespace App\Listeners;

use App\Events\InvitationAccepted;
use App\Models\People\StaffMember;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Links a staff record to the account that accepted the invitation sent from that record. The acceptance proves the
 * person controls the invited email address; nothing is linked by matching names, emails or phone numbers alone.
 */
class LinkStaffAccount
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(InvitationAccepted $event): void
    {
        $staff = StaffMember::query()->where('invitation_id', $event->invitation->getKey())->whereNull('user_id')->first();

        if ($staff === null) {
            return;
        }

        try {
            $staff->forceFill(['user_id' => $event->user->getKey()])->save();
        } catch (UniqueConstraintViolationException) {
            // The account is already linked to another staff record of this school: leave both records unchanged.
            return;
        }

        $this->audit->record('staff.account_linked', $staff, ['user_id' => $event->user->getKey()], actor: $event->user);
    }
}
