<?php

namespace App\Services\Attendance;

use App\Enums\Academic\AttendanceStatus;
use App\Enums\People\EmploymentStatus;
use App\Enums\Permission;
use App\Models\Attendance\AttendanceCorrection;
use App\Models\Attendance\StaffAttendance;
use App\Models\People\StaffMember;
use App\Models\User;
use App\Services\Academic\AcademicPolicy;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Daily staff attendance. Who is on the register comes from the staff records: people still employed by the school
 * (active, on leave or suspended) whose employment had started. Employment status and daily attendance are separate:
 * a teacher on leave is still employed, and is marked (for example excused) day by day.
 */
class StaffAttendanceService
{
    use AuthorizesActions;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AcademicPolicy $policy,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Staff expected on the date, with their entry if one was recorded.
     *
     * @return Collection<int, StaffMember>
     */
    public function register(User $actor, CarbonImmutable $date): Collection
    {
        $this->authorize($actor, Permission::StaffAttendanceView, 'You do not have permission to view staff attendance.');

        $entries = StaffAttendance::query()->where('attendance_date', $date->toDateString())->with('recorder:id,name')->get()->keyBy('staff_member_id');

        return StaffMember::query()
            ->whereIn('employment_status', array_map(fn (EmploymentStatus $s) => $s->value, array_filter(EmploymentStatus::cases(), fn ($s) => $s->isEmployed())))
            ->where(fn ($q) => $q->whereNull('employment_date')->orWhere('employment_date', '<=', $date->toDateString()))
            ->orderBy('last_name')->orderBy('first_name')->get()
            ->each(fn (StaffMember $staff) => $staff->setRelation('attendanceEntry', $entries[$staff->getKey()] ?? null));
    }

    /**
     * Records the day's entries for staff who have none yet. Existing entries change only through correct().
     *
     * @param  array<int|string, array{status: string, arrived_at?: string|null, departed_at?: string|null, remarks?: string|null}>  $entries  keyed by staff id
     */
    public function record(User $actor, string $date, array $entries): int
    {
        $this->authorize($actor, Permission::StaffAttendanceRecord, 'You do not have permission to record staff attendance.');
        $day = CarbonImmutable::parse($date)->startOfDay();

        if ($day->isAfter(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['date' => 'Attendance cannot be recorded for a future date.']);
        }

        if ($entries === []) {
            throw ValidationException::withMessages(['entries' => 'Mark at least one staff member.']);
        }

        $expected = $this->register($actor, $day)->keyBy('id');
        $errors = [];

        foreach ($entries as $id => $entry) {
            $staff = $expected[(int) $id] ?? null;

            if ($staff === null) {
                $errors["entries.{$id}.status"] = 'This person is not on the staff register for that day.';
            } elseif ($staff->getRelation('attendanceEntry') !== null) {
                $errors["entries.{$id}.status"] = "{$staff->full_name} already has an entry for this day. Correct it instead.";
            } else {
                $errors += $this->entryErrors("entries.{$id}", $entry);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        try {
            DB::transaction(function () use ($actor, $day, $entries) {
                foreach ($entries as $id => $entry) {
                    (new StaffAttendance)->forceFill([
                        'staff_member_id' => (int) $id,
                        'attendance_date' => $day->toDateString(),
                        'recorded_by' => $actor->getKey(),
                    ] + $this->values($entry))->save();
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['entries' => 'Someone recorded some of these entries at the same time. Reload the register.']);
        }

        $this->audit->record('staff_attendance.recorded', null, [
            'date' => $day->toDateString(),
            'count' => count($entries),
            'counts' => collect($entries)->countBy('status')->all(),
        ], actor: $actor);

        return count($entries);
    }

    /**
     * @param  array{status: string, arrived_at?: string|null, departed_at?: string|null, remarks?: string|null}  $entry
     */
    public function correct(User $actor, StaffAttendance $attendance, array $entry, string $reason): StaffAttendance
    {
        $this->authorize($actor, Permission::StaffAttendanceCorrect, 'You do not have permission to correct staff attendance.');

        if (mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => 'Give a reason for the correction (at least 5 characters).']);
        }

        if (($errors = $this->entryErrors('entry', $entry)) !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($actor, $attendance, $entry, $reason) {
            $locked = StaffAttendance::query()->whereKey($attendance->getKey())->lockForUpdate()->firstOrFail();
            $values = $this->values($entry);

            if ($locked->status !== $values['status']) {
                (new AttendanceCorrection)->forceFill([
                    'staff_attendance_id' => $locked->getKey(),
                    'old_status' => $locked->status,
                    'new_status' => $values['status'],
                    'reason' => trim($reason),
                    'corrected_by' => $actor->getKey(),
                ])->save();
            }

            $locked->forceFill($values + ['updated_by' => $actor->getKey()])->save();
        });

        $this->audit->record('staff_attendance.corrected', $attendance->staffMember, [
            'date' => CarbonImmutable::parse($attendance->attendance_date)->toDateString(),
            'to' => $entry['status'],
            'reason' => trim($reason),
        ], actor: $actor);

        return $attendance->refresh();
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, string>
     */
    private function entryErrors(string $prefix, array $entry): array
    {
        $errors = [];

        if (! in_array((string) ($entry['status'] ?? ''), $this->policy->attendanceStatuses(), true)) {
            $errors["{$prefix}.status"] = 'Choose one of the school\'s attendance statuses.';
        }

        foreach (['arrived_at', 'departed_at'] as $field) {
            $value = $entry[$field] ?? null;

            if ($value !== null && $value !== '' && ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $value)) {
                $errors["{$prefix}.{$field}"] = 'Use a time such as 07:45.';
            }
        }

        if (! empty($entry['arrived_at']) && ! empty($entry['departed_at']) && $entry['departed_at'] < $entry['arrived_at'] && ! isset($errors["{$prefix}.departed_at"])) {
            $errors["{$prefix}.departed_at"] = 'Departure cannot be before arrival.';
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function values(array $entry): array
    {
        $remarks = isset($entry['remarks']) ? trim((string) $entry['remarks']) : '';

        return [
            'status' => AttendanceStatus::from($entry['status']),
            'arrived_at' => ($entry['arrived_at'] ?? '') ?: null,
            'departed_at' => ($entry['departed_at'] ?? '') ?: null,
            'remarks' => $remarks === '' ? null : mb_substr($remarks, 0, 255),
        ];
    }
}
