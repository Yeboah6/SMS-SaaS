<?php

namespace App\Services\Academic;

use App\Enums\Academic\AttendanceStatus;
use App\Services\Configuration\SchoolConfigurationService;

/**
 * The school's academic policies (Settings → Academic policies), read from the current settings on every call. Every
 * default is the strict choice, so a school that never saved the settings gets the safest behaviour.
 */
class AcademicPolicy
{
    public function __construct(private readonly SchoolConfigurationService $configuration) {}

    public function sharedSubjectTeaching(): bool
    {
        return (bool) $this->get('shared_subject_teaching');
    }

    public function publishIncompleteResults(): bool
    {
        return (bool) $this->get('publish_incomplete_results');
    }

    public function promotionMinimumAverage(): ?int
    {
        $value = $this->get('promotion_minimum_average');

        return $value === null ? null : (int) $value;
    }

    public function promotionMinimumAttendance(): ?int
    {
        $value = $this->get('promotion_minimum_attendance');

        return $value === null ? null : (int) $value;
    }

    public function showPositions(): bool
    {
        return (bool) $this->get('show_positions');
    }

    /**
     * Attendance statuses the school offers (Settings → Attendance); Present and Absent are always offered.
     *
     * @return array<int, string>
     */
    public function attendanceStatuses(): array
    {
        $attendance = $this->configuration->settings('attendance')['values'];
        $chosen = (array) ($attendance['statuses'] ?? []);

        return array_values(array_filter(
            AttendanceStatus::values(),
            fn (string $status) => in_array($status, ['present', 'absent'], true) || in_array($status, $chosen, true),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function attendanceSettings(): array
    {
        return $this->configuration->settings('attendance')['values'];
    }

    /**
     * ISO weekdays (1 = Monday) the school is open, from Settings → Attendance.
     *
     * @return array<int, int>
     */
    public function schoolDays(): array
    {
        $days = (array) ($this->attendanceSettings()['days'] ?? []);

        return array_values(array_map(
            fn (string $day) => array_search($day, SchoolConfigurationService::WEEKDAYS, true) + 1,
            array_filter($days, fn ($day) => in_array($day, SchoolConfigurationService::WEEKDAYS, true)),
        ));
    }

    private function get(string $key): mixed
    {
        // Read every time: a cached copy could outlive a settings change made earlier in the same request.
        return $this->configuration->settings('academics')['values'][$key] ?? null;
    }
}
