<?php

namespace App\Services\People;

use App\Models\People\StaffMember;
use App\Models\People\Student;
use Illuminate\Validation\ValidationException;

/**
 * Admission and staff numbers in each school's own format, e.g. ADM/2027/0001 and STF0001. Numbers are taken from a
 * locked per-school sequence and skip any value already used (for example one entered by hand), so they never collide.
 * Numbers sent by the browser are only accepted through acceptAdmissionNumber()/acceptStaffNumber().
 */
class NumberingService
{
    private const MAX_ATTEMPTS = 1000;

    public function __construct(private readonly SequenceGenerator $sequences, private readonly PeopleSettings $settings) {}

    public function nextAdmissionNumber(int $year): string
    {
        $settings = $this->settings->all();
        $sequence = $settings['admission_include_year'] ? "admission:{$year}" : 'admission';

        for ($i = 0; $i < self::MAX_ATTEMPTS; $i++) {
            $number = $this->formatAdmission($settings, $year, $this->sequences->next($sequence));

            if (! Student::withTrashed()->where('admission_number', $number)->exists()) {
                return $number;
            }
        }

        throw ValidationException::withMessages(['admission_number' => 'No free admission number was found. Check the numbering settings.']);
    }

    /** Example of the next number in the current format, without taking it. */
    public function admissionExample(int $year): string
    {
        return $this->formatAdmission($this->settings->all(), $year, 1);
    }

    /** A number typed by an administrator, accepted only when the school allows it and it is free. */
    public function acceptAdmissionNumber(string $number, ?Student $except = null): string
    {
        $number = strtoupper(trim($number));

        if (! $this->settings->get('allow_manual_admission_numbers')) {
            throw ValidationException::withMessages(['admission_number' => 'This school assigns admission numbers automatically.']);
        }

        if (! preg_match('/^[A-Z0-9][A-Z0-9\/-]{0,39}$/', $number)) {
            throw ValidationException::withMessages(['admission_number' => 'Use letters, digits, "/" and "-" only (at most 40 characters).']);
        }

        $taken = Student::withTrashed()->where('admission_number', $number)->when($except, fn ($q) => $q->whereKeyNot($except->getKey()))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['admission_number' => 'This admission number is already used in your school.']);
        }

        return $number;
    }

    public function nextStaffNumber(): string
    {
        $settings = $this->settings->all();

        for ($i = 0; $i < self::MAX_ATTEMPTS; $i++) {
            $number = strtoupper((string) $settings['staff_prefix']).str_pad((string) $this->sequences->next('staff'), (int) $settings['staff_digits'], '0', STR_PAD_LEFT);

            if (! StaffMember::withTrashed()->where('staff_number', $number)->exists()) {
                return $number;
            }
        }

        throw ValidationException::withMessages(['staff_number' => 'No free staff number was found. Check the numbering settings.']);
    }

    /** Example of a staff number in the current format, without taking one. */
    public function staffExample(): string
    {
        $settings = $this->settings->all();

        return strtoupper((string) $settings['staff_prefix']).str_pad('1', (int) $settings['staff_digits'], '0', STR_PAD_LEFT);
    }

    /** A staff number from the school's own records (for example a government staff ID). */
    public function acceptStaffNumber(string $number, ?StaffMember $except = null): string
    {
        $number = strtoupper(trim($number));

        if (! preg_match('/^[A-Z0-9][A-Z0-9\/-]{0,29}$/', $number)) {
            throw ValidationException::withMessages(['staff_number' => 'Use letters, digits, "/" and "-" only (at most 30 characters).']);
        }

        if (StaffMember::withTrashed()->where('staff_number', $number)->when($except, fn ($q) => $q->whereKeyNot($except->getKey()))->exists()) {
            throw ValidationException::withMessages(['staff_number' => 'This staff ID is already used in your school.']);
        }

        return $number;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function formatAdmission(array $settings, int $year, int $value): string
    {
        $parts = array_filter([
            strtoupper((string) $settings['admission_prefix']),
            $settings['admission_include_year'] ? (string) $year : null,
            str_pad((string) $value, (int) $settings['admission_digits'], '0', STR_PAD_LEFT),
        ], fn (?string $part): bool => $part !== null && $part !== '');

        return implode((string) ($settings['admission_separator'] ?? ''), $parts);
    }
}
