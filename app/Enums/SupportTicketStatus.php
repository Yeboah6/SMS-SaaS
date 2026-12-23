<?php

namespace App\Enums;

enum SupportTicketStatus: string
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case WaitingOnSchool = 'waiting_on_school';
    case Resolved = 'resolved';
    case Closed = 'closed';

    public function isActive(): bool
    {
        return in_array($this, [self::Open, self::InProgress, self::WaitingOnSchool], true);
    }

    /** A closed ticket can only be reopened; every other change is allowed. */
    public function canTransitionTo(self $status): bool
    {
        return $this !== $status && ($this !== self::Closed || $status === self::Open);
    }

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::InProgress => 'In progress',
            self::WaitingOnSchool => 'Waiting on school',
            self::Resolved => 'Resolved',
            self::Closed => 'Closed',
        };
    }
}
