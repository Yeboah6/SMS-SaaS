<?php

namespace App\Services\Sms;

use App\Enums\Sms\SmsRecipientType;
use App\Models\People\Guardian;
use App\Models\People\StaffMember;
use App\Models\People\Student;
use App\Models\User;

/**
 * Phase 13. Where a member's mobile number comes from: the school's own record of that person (guardian, staff or
 * student record linked to the account, in the current school), and only then the number on the account. A message
 * to a parent uses the guardian record first.
 */
class SmsContacts
{
    /**
     * @return array{type: SmsRecipientType, id: int|null, name: string, phone: string|null}
     */
    public function forUser(User $user, ?string $audience = null): array
    {
        $order = $audience === 'parent' ? ['guardian', 'staff', 'student'] : ($audience === 'student' ? ['student', 'guardian', 'staff'] : ['staff', 'guardian', 'student']);

        foreach ($order as $kind) {
            $record = match ($kind) {
                'guardian' => Guardian::query()->where('user_id', $user->getKey())->first(['id', 'first_name', 'middle_name', 'last_name', 'phone', 'alternative_phone']),
                'staff' => StaffMember::query()->where('user_id', $user->getKey())->first(['id', 'first_name', 'middle_name', 'last_name', 'phone']),
                'student' => Student::query()->where('user_id', $user->getKey())->first(['id', 'first_name', 'middle_name', 'last_name', 'phone']),
            };

            $phone = $record ? (PhoneNumber::normalize($record->phone) ?? PhoneNumber::normalize($record->alternative_phone ?? null)) : null;

            if ($phone !== null) {
                return ['type' => SmsRecipientType::from($kind), 'id' => $record->getKey(), 'name' => $record->full_name, 'phone' => $phone];
            }
        }

        return ['type' => SmsRecipientType::Member, 'id' => $user->getKey(), 'name' => (string) $user->name, 'phone' => PhoneNumber::normalize($user->phone)];
    }
}
