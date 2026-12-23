<?php

namespace App\Enums;

enum MembershipStatus: string
{
    /** Invited, invitation not yet accepted. Grants no access. */
    case Invited = 'invited';
    /** The only status that grants access to the school. */
    case Active = 'active';
    /** Temporarily blocked by the school or platform; can be reinstated. */
    case Suspended = 'suspended';
    /** Ended. Kept as history; the person can only return through a new invitation. */
    case Revoked = 'revoked';

    public function grantsAccess(): bool
    {
        return $this === self::Active;
    }

    /**
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Invited => [self::Active, self::Revoked],
            self::Active => [self::Suspended, self::Revoked],
            self::Suspended => [self::Active, self::Revoked],
            self::Revoked => [self::Invited],
        };
    }

    public function canTransitionTo(self $status): bool
    {
        return in_array($status, $this->allowedTransitions(), true);
    }
}
