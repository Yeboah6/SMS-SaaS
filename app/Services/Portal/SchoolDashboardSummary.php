<?php

namespace App\Services\Portal;

use App\Enums\Academic\AttendanceStatus;
use App\Enums\People\EmploymentStatus;
use App\Enums\People\RecordStatus;
use App\Enums\People\StaffCategory;
use App\Enums\People\StudentStatus;
use App\Enums\Permission;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Attendance\StaffAttendance;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Finance\FeeInvoice;
use App\Models\People\StaffMember;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Finance\FinanceReports;
use App\Services\Finance\FinanceSettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Phase 12. The extra school dashboard figures, each shown only to holders of the permission that already lets them
 * see the underlying records (students.view for students, finance.view for fees, and so on). Counts and sums come from
 * the school's own records; nothing is invented and no permission is granted to make a panel appear.
 */
class SchoolDashboardSummary
{
    public function __construct(private readonly FinanceReports $reports, private readonly FinanceSettings $finance) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $user): array
    {
        $can = fn (Permission $p) => $user->hasPermissionTo($p->value);

        return [
            'students' => $can(Permission::StudentsView) ? $this->students() : null,
            'staff' => $can(Permission::StaffView) || $can(Permission::TeachersView) ? $this->staff($can(Permission::StaffView)) : null,
            'classes' => $can(Permission::ClassesView) ? [
                'classes' => SchoolClass::query()->where('status', RecordStatus::Active->value)->count(),
                'streams' => ClassStream::query()->whereHas('schoolClass', fn ($q) => $q->where('status', RecordStatus::Active->value))->count(),
            ] : null,
            'staffAttendance' => $can(Permission::StaffAttendanceView) ? $this->staffAttendance() : null,
            'fees' => $can(Permission::FinanceView) ? $this->fees() : null,
            'activity' => $can(Permission::UsersManage) || $can(Permission::SchoolSettingsManage) ? $this->activity() : null,
        ];
    }

    /**
     * @return array{total: int, active: int, applicants: int}
     */
    private function students(): array
    {
        $byStatus = Student::query()->groupBy('status')->pluck(DB::raw('COUNT(*)'), 'status');

        return [
            'total' => (int) $byStatus->except([StudentStatus::Applicant->value])->sum(),
            'active' => (int) ($byStatus[StudentStatus::Active->value] ?? 0),
            'applicants' => (int) ($byStatus[StudentStatus::Applicant->value] ?? 0),
        ];
    }

    /**
     * @return array{teachers: int, staff: int|null}
     */
    private function staff(bool $allStaff): array
    {
        $employed = StaffMember::query()->whereIn('employment_status', [EmploymentStatus::Active->value, EmploymentStatus::OnLeave->value, EmploymentStatus::Suspended->value]);

        return [
            'teachers' => (clone $employed)->where('category', StaffCategory::Teaching->value)->count(),
            'staff' => $allStaff ? $employed->count() : null,
        ];
    }

    /**
     * @return array{recorded: int, present: int, absent: int, employed: int}
     */
    private function staffAttendance(): array
    {
        $marks = StaffAttendance::query()->where('attendance_date', CarbonImmutable::today()->toDateString())
            ->groupBy('status')->pluck(DB::raw('COUNT(*)'), 'status');

        return [
            'recorded' => (int) $marks->sum(),
            'present' => (int) (($marks[AttendanceStatus::Present->value] ?? 0) + ($marks[AttendanceStatus::Late->value] ?? 0)),
            'absent' => (int) ($marks[AttendanceStatus::Absent->value] ?? 0),
            'employed' => StaffMember::query()->where('employment_status', EmploymentStatus::Active->value)->count(),
        ];
    }

    /**
     * Outstanding fees on open invoices, and money collected this month and today (net of refunds and reversals).
     *
     * @return array<string, mixed>
     */
    private function fees(): array
    {
        $currency = $this->finance->currency();
        $today = CarbonImmutable::today();
        $open = FeeInvoice::query()->open()->get(['id', 'total', 'amount_paid', 'currency', 'due_date', 'status']);

        return [
            'currency' => $currency,
            'outstanding' => $open->reduce(fn (Money $t, FeeInvoice $i) => $t->plus($i->balance()), Money::zero($currency))->amount(),
            'openInvoices' => $open->count(),
            'overdueInvoices' => $open->filter(fn (FeeInvoice $i) => $i->isOverdue($today))->count(),
            'collectedThisMonth' => $this->reports->collected($today->startOfMonth()->toDateString(), $today->toDateString())->amount(),
            'collectedToday' => $this->reports->collected($today->toDateString(), $today->toDateString())->amount(),
        ];
    }

    /**
     * The latest actions in the school's audit log, without their details.
     *
     * @return array<int, array<string, mixed>>
     */
    private function activity(): array
    {
        return SchoolAuditLog::query()->with('actor:id,name')->latest('id')->limit(8)->get(['id', 'user_id', 'action', 'created_at'])
            ->map(fn (SchoolAuditLog $log) => [
                'id' => $log->id,
                'label' => ucfirst(str_replace(['_', '.'], [' ', ': '], $log->action)),
                'actor' => $log->actor?->name,
                'at' => $log->created_at?->toIso8601String(),
            ])->all();
    }
}
