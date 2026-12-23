<?php

namespace App\Exceptions\Access;

use App\Enums\MembershipStatus;
use DomainException;

class InvalidMembershipTransitionException extends DomainException
{
    public static function between(MembershipStatus $from, MembershipStatus $to): self
    {
        return new self("A {$from->value} membership cannot become {$to->value}.");
    }
}
