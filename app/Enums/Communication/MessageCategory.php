<?php

namespace App\Enums\Communication;

use App\Enums\Concerns\HasLabels;

/**
 * Phase 12. The kinds of school message a member can set preferences for. Payment confirmations always reach the
 * notification centre (members may still turn their email copy off), and account messages (invitations, access and
 * subscription alerts) cannot be turned off at all: preferences never silence them.
 */
enum MessageCategory: string
{
    use HasLabels;

    case Announcements = 'announcements';
    case Academic = 'academic';
    case Attendance = 'attendance';
    case Fees = 'fees';
    case Payments = 'payments';
    case Account = 'account';

    public function label(): string
    {
        return match ($this) {
            self::Announcements => 'School announcements',
            self::Academic => 'Academic notices',
            self::Attendance => 'Attendance alerts',
            self::Fees => 'Fee reminders',
            self::Payments => 'Payment confirmations',
            self::Account => 'Account and security',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Announcements => 'Announcements published by the school for you.',
            self::Academic => 'Published results and report cards, and admissions of children linked to you.',
            self::Attendance => 'When a child linked to you is marked absent.',
            self::Fees => 'Reminders about unpaid school fees.',
            self::Payments => 'Receipts for fee payments and refunds. Always shown in the app.',
            self::Account => 'Invitations, access changes and subscription alerts. Always on.',
        };
    }

    /** Members can change this category's channels (Account cannot be changed at all). */
    public function configurable(): bool
    {
        return $this !== self::Account;
    }

    /**
     * Channels that stay on whatever the member chooses.
     *
     * @return array<int, CommunicationChannel>
     */
    public function mandatory(): array
    {
        return match ($this) {
            self::Payments => [CommunicationChannel::InApp],
            self::Account => [CommunicationChannel::InApp, CommunicationChannel::Email],
            default => [],
        };
    }

    public function isMandatory(CommunicationChannel $channel): bool
    {
        return in_array($channel, $this->mandatory(), true);
    }
}
