<?php

namespace App\Exceptions\Access;

use RuntimeException;

class InvitationException extends RuntimeException
{
    public const INVALID = 'invalid';
    public const EXPIRED = 'expired';
    public const REVOKED = 'revoked';
    public const ACCEPTED = 'accepted';
    public const EMAIL_MISMATCH = 'email_mismatch';
    public const LOGIN_REQUIRED = 'login_required';
    public const MEMBERSHIP_BLOCKED = 'membership_blocked';
    public const ALREADY_MEMBER = 'already_member';

    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : "Invitation cannot be used: {$reason}.");
    }
}
