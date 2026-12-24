<?php

namespace App\Http\Controllers\School\Attendance;

use App\Enums\Academic\AttendanceStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Attendance\AttendanceCorrection;
use App\Models\Attendance\StaffAttendance;
use App\Models\People\StaffMember;
use App\Services\Academic\AcademicPolicy;
use App\Services\Attendance\AttendanceSummary;
use App\Services\Attendance\StaffAttendanceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The daily staff register: record the day in bulk, correct an entry with a reason, and see each person's rate. */
class StaffAttendanceController extends Controller
{
    public function __construct(private readonly StaffAttendanceService $attendance, private readonly AcademicPolicy $policy) {}

    public function index(Request $request, AttendanceSummary $summary): Response
    {
        $data = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $user = $request->user();
        $date = CarbonImmutable::parse($data['date'] ?? CarbonImmutable::today()->toDateString());
        $from = $data['from'] ?? $date->startOfMonth()->toDateString();
        $to = $data['to'] ?? $date->toDateString();

        $staff = $this->attendance->register($user, $date);
        $rates = $summary->staff($from, $to);
        $corrections = AttendanceCorrection::query()
            ->whereIn('staff_attendance_id', StaffAttendance::query()->where('attendance_date', $date->toDateString())->select('id'))
            ->with(['corrector:id,name', 'staffEntry:id,staff_member_id', 'staffEntry.staffMember:id,first_name,middle_name,last_name'])
            ->latest('id')->get();

        return Inertia::render('school/staff-attendance/index', [
            'date' => $date->toDateString(),
            'dateLabel' => $date->format('l j F Y'),
            'isFuture' => $date->isAfter(CarbonImmutable::today()),
            'range' => ['from' => $from, 'to' => $to],
            'staff' => $staff->map(fn (StaffMember $s) => [
                'id' => (string) $s->getKey(),
                'publicId' => $s->public_id,
                'name' => $s->full_name,
                'staffNumber' => $s->staff_number,
                'category' => $s->category->value,
                'employmentStatus' => $s->employment_status->value,
                'entry' => ($entry = $s->getRelation('attendanceEntry')) === null ? null : [
                    'id' => (string) $entry->getKey(),
                    'status' => $entry->status->value,
                    'arrivedAt' => $entry->arrived_at ? substr((string) $entry->arrived_at, 0, 5) : null,
                    'departedAt' => $entry->departed_at ? substr((string) $entry->departed_at, 0, 5) : null,
                    'remarks' => $entry->remarks,
                    'recordedBy' => $entry->recorder?->name,
                ],
                'rate' => $rates[$s->getKey()] ?? null,
            ])->values()->all(),
            'corrections' => $corrections->map(fn (AttendanceCorrection $c) => [
                'name' => $c->staffEntry?->staffMember?->full_name,
                'from' => $c->old_status->value,
                'to' => $c->new_status->value,
                'reason' => $c->reason,
                'by' => $c->corrector?->name,
                'at' => $c->created_at?->toIso8601String(),
            ])->all(),
            'statuses' => array_map(fn (string $s) => ['value' => $s, 'label' => AttendanceStatus::from($s)->label()], $this->policy->attendanceStatuses()),
            'can' => [
                'record' => $user->hasPermissionTo(Permission::StaffAttendanceRecord->value),
                'correct' => $user->hasPermissionTo(Permission::StaffAttendanceCorrect->value),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'entries' => ['required', 'array', 'max:1000'],
            'entries.*.status' => ['required', 'string'],
            'entries.*.arrived_at' => ['nullable', 'string', 'max:5'],
            'entries.*.departed_at' => ['nullable', 'string', 'max:5'],
            'entries.*.remarks' => ['nullable', 'string', 'max:255'],
        ]);

        $count = $this->attendance->record($request->user(), $data['date'], $data['entries']);

        return redirect('/school/staff-attendance?date='.$data['date'])->with('success', "{$count} ".str('entry')->plural($count).' recorded.');
    }

    public function update(Request $request, StaffAttendance $entry): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string'],
            'arrived_at' => ['nullable', 'string', 'max:5'],
            'departed_at' => ['nullable', 'string', 'max:5'],
            'remarks' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $this->attendance->correct($request->user(), $entry, $data, $data['reason']);

        return back()->with('success', 'Entry corrected.');
    }
}
