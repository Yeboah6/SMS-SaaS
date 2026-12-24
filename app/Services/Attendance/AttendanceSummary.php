<?php

namespace App\Services\Attendance;

use App\Enums\Academic\AttendanceStatus;
use App\Models\Attendance\StaffAttendance;
use App\Models\Attendance\StudentAttendance;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\DB;

/**
 * Attendance counts and percentages, computed in SQL from the recorded marks. The attendance rate is the share of
 * marks that are Present or Late; days without a register are not counted at all.
 */
class AttendanceSummary
{
    public function __construct(private readonly SchoolContext $context) {}

    /**
     * Per student: counts by status, total marks, attended and rate. Students without marks are left out.
     *
     * @param  array<int, int>  $studentIds
     * @return array<int, array{counts: array<string, int>, total: int, attended: int, rate: float|null}>
     */
    public function students(array $studentIds, ?string $from = null, ?string $to = null, ?int $termId = null): array
    {
        if ($studentIds === []) {
            return [];
        }

        $rows = StudentAttendance::query()
            ->join('attendance_sessions', 'attendance_sessions.id', '=', 'student_attendance.attendance_session_id')
            ->whereIn('student_attendance.student_id', $studentIds)
            ->when($from, fn ($q) => $q->where('attendance_sessions.session_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('attendance_sessions.session_date', '<=', $to))
            ->when($termId, fn ($q) => $q->where('attendance_sessions.academic_term_id', $termId))
            ->groupBy('student_attendance.student_id', 'student_attendance.status')
            ->get([DB::raw('student_attendance.student_id as student_id'), DB::raw('student_attendance.status as mark'), DB::raw('COUNT(*) as total')]);

        $summary = [];

        foreach ($rows->groupBy('student_id') as $id => $marks) {
            $summary[(int) $id] = $this->summarise($marks->mapWithKeys(fn ($row) => [$row->mark => (int) $row->total])->all());
        }

        return $summary;
    }

    /**
     * @return array{counts: array<string, int>, total: int, attended: int, rate: float|null}
     */
    public function student(int $studentId, ?string $from = null, ?string $to = null, ?int $termId = null): array
    {
        return $this->students([$studentId], $from, $to, $termId)[$studentId] ?? $this->summarise([]);
    }

    /**
     * One row per class (and stream) register in the range: registers taken, marks by status and the rate.
     *
     * @param  array<int, int>|null  $classIds  null: every class
     * @return array<int, array<string, mixed>>
     */
    public function classes(?array $classIds, ?string $from, ?string $to, ?int $termId = null): array
    {
        $sessions = fn () => DB::table('attendance_sessions')
            ->where('attendance_sessions.school_id', $this->context->idOrFail())
            ->when($classIds !== null, fn ($q) => $q->whereIn('attendance_sessions.school_class_id', $classIds ?: [0]))
            ->when($from, fn ($q) => $q->where('attendance_sessions.session_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('attendance_sessions.session_date', '<=', $to))
            ->when($termId, fn ($q) => $q->where('attendance_sessions.academic_term_id', $termId));

        $registers = $sessions()
            ->join('school_classes', 'school_classes.id', '=', 'attendance_sessions.school_class_id')
            ->leftJoin('class_streams', 'class_streams.id', '=', 'attendance_sessions.class_stream_id')
            ->groupBy('attendance_sessions.school_class_id', 'attendance_sessions.class_stream_id', 'school_classes.name', 'school_classes.level', 'class_streams.name')
            ->orderBy('school_classes.level')->orderBy('school_classes.name')->orderBy('class_streams.name')
            ->get([
                'attendance_sessions.school_class_id as class_id', 'attendance_sessions.class_stream_id as stream_id',
                'school_classes.name as class_name', 'class_streams.name as stream_name', DB::raw('COUNT(*) as registers'),
            ]);

        $marks = $sessions()
            ->join('student_attendance', 'student_attendance.attendance_session_id', '=', 'attendance_sessions.id')
            ->groupBy('attendance_sessions.school_class_id', 'attendance_sessions.class_stream_id', 'student_attendance.status')
            ->get(['attendance_sessions.school_class_id as class_id', 'attendance_sessions.class_stream_id as stream_id', 'student_attendance.status as mark', DB::raw('COUNT(*) as total')])
            ->groupBy(fn ($r) => $r->class_id.'-'.($r->stream_id ?? 0));

        return $registers->map(fn ($r) => [
            'classId' => (int) $r->class_id,
            'streamId' => $r->stream_id ? (int) $r->stream_id : null,
            'name' => trim($r->class_name.' '.($r->stream_name ?? '')),
            'registers' => (int) $r->registers,
        ] + $this->summarise(($marks[$r->class_id.'-'.($r->stream_id ?? 0)] ?? collect())->mapWithKeys(fn ($m) => [$m->mark => (int) $m->total])->all()))->values()->all();
    }

    /**
     * Per staff member over the range.
     *
     * @return array<int, array{counts: array<string, int>, total: int, attended: int, rate: float|null}>
     */
    public function staff(?string $from, ?string $to, ?int $staffId = null): array
    {
        $rows = StaffAttendance::query()
            ->when($from, fn ($q) => $q->where('attendance_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('attendance_date', '<=', $to))
            ->when($staffId, fn ($q) => $q->where('staff_member_id', $staffId))
            ->groupBy('staff_member_id', 'status')
            ->get(['staff_member_id', DB::raw('status as mark'), DB::raw('COUNT(*) as total')]);

        $summary = [];

        foreach ($rows->groupBy('staff_member_id') as $id => $marks) {
            $summary[(int) $id] = $this->summarise($marks->mapWithKeys(fn ($row) => [$row->mark => (int) $row->total])->all());
        }

        return $summary;
    }

    /**
     * @param  array<string, int>  $counts
     * @return array{counts: array<string, int>, total: int, attended: int, rate: float|null}
     */
    public function summarise(array $counts): array
    {
        $all = [];

        foreach (AttendanceStatus::values() as $status) {
            $all[$status] = (int) ($counts[$status] ?? 0);
        }

        $total = array_sum($all);
        $attended = $all[AttendanceStatus::Present->value] + $all[AttendanceStatus::Late->value];

        return [
            'counts' => $all,
            'total' => $total,
            'attended' => $attended,
            'rate' => $total > 0 ? round($attended * 100 / $total, 1) : null,
        ];
    }
}
