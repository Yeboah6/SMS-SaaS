<?php

namespace App\Http\Controllers\School\Academic;

use App\Enums\Academic\ExaminationStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsAcademics;
use App\Models\Academic\AcademicTerm;
use App\Models\Examinations\Examination;
use App\Services\Academic\AcademicReports;
use App\Services\Academic\TeacherScope;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Academic reports from the school's own records: attendance (students and staff), performance of published
 * examinations by class and subject, promotions, teaching load and timetable coverage. Class-level reports follow
 * the user's teaching scope.
 */
class AcademicReportController extends Controller
{
    use PresentsAcademics;

    public const REPORTS = ['student-attendance', 'staff-attendance', 'performance', 'promotions', 'teaching-load', 'timetable'];

    public function __invoke(Request $request, AcademicReports $reports): Response
    {
        $data = $request->validate([
            'report' => ['nullable', 'in:'.implode(',', self::REPORTS)],
            'year' => ['nullable', 'integer'],
            'term' => ['nullable', 'integer'],
            'class' => ['nullable', 'integer'],
            'stream' => ['nullable', 'integer'],
            'subject' => ['nullable', 'integer'],
            'examination' => ['nullable', 'string', 'size:26'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $user = $request->user();
        $available = $this->available($user);
        $report = in_array($data['report'] ?? null, $available, true) ? $data['report'] : ($available[0] ?? null);
        abort_if($report === null, 403);

        $term = empty($data['term']) ? $this->currentTerm() : AcademicTerm::query()->findOrFail($data['term']);
        $examinations = Examination::query()->where('status', ExaminationStatus::Published->value)
            ->with(['term:id,name', 'academicYear:id,name'])->orderByDesc('starts_on')->limit(50)->get();
        $examination = empty($data['examination']) ? $examinations->first() : Examination::query()->where('public_id', $data['examination'])->first();

        $result = match ($report) {
            'student-attendance' => $reports->studentAttendance($user, [
                'term' => $term?->getKey(),
                'from' => $data['from'] ?? null,
                'to' => $data['to'] ?? null,
                'class' => $data['class'] ?? null,
                'stream' => $data['stream'] ?? null,
            ]),
            'staff-attendance' => $reports->staffAttendance($data['from'] ?? $term?->start_date?->toDateString(), $data['to'] ?? $term?->end_date?->toDateString()),
            'performance' => $examination === null ? null : $this->performance($reports->performance($user, $examination), $data),
            'promotions' => $reports->promotions(empty($data['year']) ? null : (int) $data['year']),
            'teaching-load' => $reports->teachingLoad($term),
            'timetable' => $term === null ? [] : $reports->timetableCoverage($term),
        };

        return Inertia::render('school/academic-reports/index', [
            'report' => $report,
            'available' => $available,
            'result' => $result,
            'filters' => [
                'year' => (string) ($data['year'] ?? ''),
                'term' => $term ? (string) $term->getKey() : '',
                'class' => (string) ($data['class'] ?? ''),
                'stream' => (string) ($data['stream'] ?? ''),
                'subject' => (string) ($data['subject'] ?? ''),
                'examination' => $examination?->public_id ?? '',
                'from' => $data['from'] ?? '',
                'to' => $data['to'] ?? '',
            ],
            'termLabel' => $term ? $term->name.' · '.$term->academicYear()->value('name') : null,
            'years' => $this->yearOptions(),
            'classes' => $this->classOptions(TeacherScope::for($user)),
            'subjects' => $this->subjectOptions(),
            'examinations' => $examinations->map(fn (Examination $e) => ['value' => $e->public_id, 'label' => $e->name.' · '.$e->term?->name.' '.$e->academicYear?->name])->values()->all(),
        ]);
    }

    /**
     * Reports the user may open: each needs reports.view plus the permission of the records it reads.
     *
     * @return array<int, string>
     */
    private function available($user): array
    {
        $can = fn (Permission $p) => $user->hasPermissionTo($p->value);

        return array_values(array_filter([
            $can(Permission::AttendanceView) ? 'student-attendance' : null,
            $can(Permission::StaffAttendanceView) ? 'staff-attendance' : null,
            $can(Permission::ResultsView) || $can(Permission::ResultsPublish) ? 'performance' : null,
            $can(Permission::StudentsPromote) ? 'promotions' : null,
            $can(Permission::TeachersView) ? 'teaching-load' : null,
            $can(Permission::TimetableView) ? 'timetable' : null,
        ]));
    }

    /**
     * Narrows the performance report to a class and/or subject when chosen.
     *
     * @param  array<string, mixed>|null  $performance
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function performance(?array $performance, array $data): ?array
    {
        if ($performance === null) {
            return null;
        }

        $performance['rows'] = array_values(array_filter($performance['rows'], fn ($row) => (empty($data['class']) || (int) $row['classId'] === (int) $data['class'])
            && (empty($data['subject']) || (int) $row['subjectId'] === (int) $data['subject'])));

        return $performance;
    }
}
