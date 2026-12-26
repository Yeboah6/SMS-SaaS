<?php

namespace App\Enums;

/**
 * What accepting an invitation does besides granting its role. A membership invitation (all invitations before Phase
 * 12) only makes the person a member. A portal invitation is sent from one guardian or student record to an email
 * address the school chose; accepting it proves control of that address and links the record to the account. It may
 * also be accepted by someone who is already a member (a teacher who is also a parent, for example).
 */
enum InvitationPurpose: string
{
    case Membership = 'membership';
    case GuardianPortal = 'guardian_portal';
    case StudentPortal = 'student_portal';

    public function isPortal(): bool
    {
        return $this !== self::Membership;
    }
}
