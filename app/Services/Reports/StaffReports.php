<?php

namespace App\Services\Reports;

use App\Enums\InvitationStatus;
use App\Enums\MembershipStatus;
use App\Enums\People\EmploymentStatus;
use App\Enums\People\Gender;
use App\Enums\People\StaffCategory;
use App\Models\Academic\TeachingAssignment;
use App\Models\People\StaffMember;
use App\Services\Reports\Concerns\BuildsReports;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 14 staff reports, from the staff records (Phase 9), teaching assignments (Phase 10) and the school audit log.
 * Whole-school reports for holders of reports.staff.view. They never show contact details, dates of birth,
 * qualifications, emergency contacts, notes or identity numbers: only names, staff numbers, roles and statuses.
 * Deleted staff records are not counted.
 */
class StaffReports
{
    use BuildsReports;

    public function __construct(private readonly SchoolContext $context) {}

    /** Staff records by employment status, split by category and gender. */
    public function population(): array
    {
        $counts = StaffMember::query()->selectRaw('employment_status, category, gender, COUNT(*) as total')
            ->groupBy('employment_status', 'category', 'gender')->get();
        $rows = [];

        foreach (EmploymentStatus::cases() as $status) {
            $of = $counts->filter(fn ($r) => $r->employment_status === $status);
            $rows[] = [
                'status' => $status->label(),
                'teaching' => (int) $of->filter(fn ($r) => $r->category === StaffCategory::Teaching)->sum('total'),
                'nonTeaching' => (int) $of->filter(fn ($r) => $r->category === StaffCategory::NonTeaching)->sum('total'),
                'female' => (int) $of->filter(fn ($r) => $r->gender === Gender::Female)->sum('total'),
                'male' => (int) $of->filter(fn ($r) => $r->gender === Gender::Male)->sum('total'),
                'total' => (int) $of->sum('total'),
            ];
        }

        $employed = collect($rows)->filter(fn ($r, $i) => EmploymentStatus::cases()[$i]->isEmployed());

        return [
            'columns' => [$this->col('status', 'Employment status'), $this->col('teaching', 'Teaching', 'number'), $this->col('nonTeaching', 'Non-teaching', 'number'),
                $this->col('female', 'Female', 'number'), $this->col('male', 'Male', 'number'), $this->col('total', 'Staff', 'number')],
            'rows' => $rows,
            'totals' => ['status' => 'All records'] + $this->sums($rows, ['teaching', 'nonTeaching', 'female', 'male', 'total']),
            'summary' => [
                ['label' => 'Employed (active, on leave, suspended)', 'value' => (string) $employed->sum('total')],
                ['label' => 'Teaching staff employed', 'value' => (string) $employed->sum('teaching')],
                ['label' => 'Non-teaching staff employed', 'value' => (string) $employed->sum('nonTeaching')],
            ],
            'period' => $this->period(null, null, 'Today'),
            'scope' => ['Whole school'],
            'chart' => ['type' => 'bar', 'x' => 'status', 'series' => [['key' => 'teaching', 'label' => 'Teaching'], ['key' => 'nonTeaching', 'label' => 'Non-teaching']]],
        ];
    }

    /** Employed staff by department or job title, split by category. */
    public function departments(array $filters): array
    {
        $by = ($filters['group'] ?? null) === 'job_title' ? 'job_title' : 'department';
        $employed = array_map(fn (EmploymentStatus $s) => $s->value, array_filter(EmploymentStatus::cases(), fn ($s) => $s->isEmployed()));
        $counts = StaffMember::query()->whereIn('employment_status', $employed)
            ->selectRaw("{$by} as name, category, COUNT(*) as total")->groupBy($by, 'category')->get()->groupBy(fn ($r) => (string) $r->name);

        $rows = $counts->map(fn ($of, $name) => [
            'name' => $name === '' ? ($by === 'department' ? 'No department recorded' : 'No job title recorded') : $name,
            'teaching' => (int) $of->filter(fn ($r) => $r->category === StaffCategory::Teaching)->sum('total'),
            'nonTeaching' => (int) $of->filter(fn ($r) => $r->category === StaffCategory::NonTeaching)->sum('total'),
            'total' => (int) $of->sum('total'),
        ])->sortByDesc('total')->values()->all();

        return [
            'columns' => [$this->col('name', $by === 'department' ? 'Department' : 'Job title'), $this->col('teaching', 'Teaching', 'number'),
                $this->col('nonTeaching', 'Non-teaching', 'number'), $this->col('total', 'Staff employed', 'number')],
            'rows' => $rows,
            'totals' => ['name' => 'Total'] + $this->sums($rows, ['teaching', 'nonTeaching', 'total']),
            'period' => $this->period(null, null, 'Today'),
            'scope' => ['Whole school', 'Staff currently employed'],
            'chart' => ['type' => 'bar', 'x' => 'name', 'series' => [['key' => 'total', 'label' => 'Staff']]],
        ];
    }

    /**
     * Subject allocation: each subject offered by each class, with the teachers whose open assignments cover it (an
     * assignment for the subject, or a class-wide one without a subject). "Not allocated" means no teacher at all.
     */
    public function allocation(array $filters, ?array $page): array
    {
        $school = $this->context->idOrFail();
        $offered = DB::table('class_subject')
            ->join('school_classes', 'school_classes.id', '=', 'class_subject.school_class_id')
            ->join('subjects', 'subjects.id', '=', 'class_subject.subject_id')
            ->where('class_subject.school_id', $school)
            ->when($filters['class'] ?? null, fn ($q, $id) => $q->where('class_subject.school_class_id', $id))
            ->orderBy('school_classes.name')->orderBy('subjects.name')
            ->get(['class_subject.school_class_id as class_id', 'class_subject.subject_id', 'class_subject.is_compulsory', 'school_classes.name as class', 'subjects.name as subject']);

        $assignments = TeachingAssignment::query()->open()
            ->whereIn('school_class_id', $offered->pluck('class_id')->unique()->values()->all() ?: [0])
            ->with(['staffMember:id,first_name,last_name', 'stream:id,name'])
            ->get(['id', 'staff_member_id', 'school_class_id', 'class_stream_id', 'subject_id'])
            ->groupBy('school_class_id');

        $rows = $offered->map(function ($o) use ($assignments) {
            $covering = ($assignments[$o->class_id] ?? collect())->filter(fn ($a) => $a->subject_id === null || (int) $a->subject_id === (int) $o->subject_id);
            $teachers = $covering->map(fn ($a) => trim(($a->staffMember?->first_name ?? '').' '.($a->staffMember?->last_name ?? '')).($a->stream ? ' ('.$a->stream->name.')' : ''))
                ->filter()->unique()->values();

            return [
                'class' => $o->class, 'subject' => $o->subject, 'compulsory' => $o->is_compulsory ? 'Compulsory' : 'Optional',
                'teachers' => $teachers->implode(', ') ?: '—', 'count' => $teachers->count(),
                'status' => $teachers->isEmpty() ? 'Not allocated' : 'Allocated',
            ];
        });

        $unallocated = $rows->where('count', 0)->count();

        if (($filters['status'] ?? null) === 'unallocated') {
            $rows = $rows->where('count', 0);
        }

        return [
            'columns' => [$this->col('class', 'Class'), $this->col('subject', 'Subject'), $this->col('compulsory', 'Offered as'),
                $this->col('teachers', 'Teachers'), $this->col('status', 'Allocation', 'status')],
            ...$this->pageArray($rows->values()->all(), $page),
            'summary' => [
                ['label' => 'Class subjects', 'value' => (string) $offered->count()],
                ['label' => 'Without a teacher', 'value' => (string) $unallocated],
            ],
            'period' => $this->period(null, null, 'Current allocations'),
            'scope' => ['Whole school', 'Open teaching assignments only'],
            'notes' => ['Ended assignments are history and are not counted. A class-wide assignment without a subject covers every subject of the class.'],
        ];
    }

    /**
     * Whether each staff member has a school account: active, invited, suspended or revoked membership, a pending
     * invitation, or none. No e-mail addresses or roles are shown.
     */
    public function accounts(array $filters, ?array $page): array
    {
        $school = $this->context->idOrFail();
        $state = "CASE
            WHEN staff_members.user_id IS NOT NULL AND school_memberships.id IS NOT NULL THEN CONCAT('membership:', school_memberships.status)
            WHEN staff_members.user_id IS NOT NULL THEN 'account'
            WHEN school_invitations.id IS NOT NULL AND school_invitations.status = '".InvitationStatus::Pending->value."' THEN
                IF(school_invitations.expires_at IS NOT NULL AND school_invitations.expires_at < ?, 'invitation:expired', 'invitation:pending')
            ELSE 'none' END";
        $now = Carbon::now()->toDateTimeString();

        $base = StaffMember::query()
            ->leftJoin('school_memberships', fn ($j) => $j->on('school_memberships.user_id', '=', 'staff_members.user_id')->where('school_memberships.school_id', $school))
            ->leftJoin('school_invitations', 'school_invitations.id', '=', 'staff_members.invitation_id');

        $counts = (clone $base)->selectRaw("{$state} as state, COUNT(*) as total", [$now])->groupBy('state')->pluck('total', 'state');

        $list = (clone $base)
            ->when($filters['category'] ?? null, fn ($q, $c) => $q->where('staff_members.category', $c))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->whereRaw("{$state} = ?", [$now, $s]))
            ->orderBy('staff_members.last_name')->orderBy('staff_members.first_name')
            ->select(['staff_members.id', 'staff_members.first_name', 'staff_members.middle_name', 'staff_members.last_name', 'staff_members.staff_number',
                'staff_members.category', 'staff_members.employment_status'])
            ->selectRaw("{$state} as state", [$now]);

        $result = $this->pageOf($list, $page, fn (StaffMember $s) => [
            'name' => $s->full_name, 'number' => $s->staff_number, 'category' => $s->category?->label(),
            'employment' => $s->employment_status?->label(), 'account' => self::accountLabel((string) $s->getAttribute('state')),
        ]);

        return [
            'columns' => [$this->col('name', 'Staff member'), $this->col('number', 'Staff no.'), $this->col('category', 'Category'),
                $this->col('employment', 'Employment'), $this->col('account', 'School account', 'status')],
            ...$result,
            'summary' => collect(self::accountStates())->map(fn ($label, $key) => ['label' => $label, 'value' => (string) (int) ($counts[$key] ?? 0)])
                ->filter(fn ($chip) => $chip['value'] !== '0')->values()->all(),
            'period' => $this->period(null, null, 'Today'),
            'scope' => ['Whole school'],
            'notes' => ['Account status is the school membership (Phase 8 access); employment status is separate and never changes the account.'],
        ];
    }

    /**
     * Sign-ins and recorded actions of each staff member with an account, from the school audit log. Needs audit.view
     * as well as reports.staff.view (it is drawn from the activity log).
     */
    public function activity(array $filters, ?array $page): array
    {
        [$from, $to, $label] = $this->range($filters, 30);
        $school = $this->context->idOrFail();

        $logs = DB::table('school_audit_logs')
            ->where('school_audit_logs.school_id', $school)
            ->when($from, fn ($q) => $q->where('school_audit_logs.created_at', '>=', $from.' 00:00:00'))
            ->when($to, fn ($q) => $q->where('school_audit_logs.created_at', '<=', $to.' 23:59:59'))
            ->whereNotNull('school_audit_logs.user_id')
            ->groupBy('school_audit_logs.user_id')
            ->selectRaw("school_audit_logs.user_id, SUM(school_audit_logs.action = 'auth.login') as logins, SUM(school_audit_logs.action <> 'auth.login') as actions, MAX(school_audit_logs.created_at) as last_at");

        $query = StaffMember::query()
            ->joinSub($logs, 'activity', 'activity.user_id', '=', 'staff_members.user_id')
            ->orderByDesc('activity.last_at')
            ->select(['staff_members.id', 'staff_members.first_name', 'staff_members.middle_name', 'staff_members.last_name', 'staff_members.staff_number',
                'staff_members.job_title', 'activity.logins', 'activity.actions', 'activity.last_at']);

        $staffWithAccounts = StaffMember::query()->whereNotNull('user_id')->count();

        return [
            'columns' => [$this->col('name', 'Staff member'), $this->col('number', 'Staff no.'), $this->col('role', 'Job title'),
                $this->col('logins', 'Sign-ins', 'number'), $this->col('actions', 'Recorded actions', 'number'), $this->col('last', 'Last activity', 'datetime')],
            ...$this->pageOf($query, $page, fn (StaffMember $s) => [
                'name' => $s->full_name, 'number' => $s->staff_number, 'role' => $s->job_title,
                'logins' => (int) $s->getAttribute('logins'), 'actions' => (int) $s->getAttribute('actions'),
                'last' => $s->getAttribute('last_at') ? Carbon::parse($s->getAttribute('last_at'))->toIso8601String() : null,
            ]),
            'summary' => [['label' => 'Staff with a school account', 'value' => (string) $staffWithAccounts]],
            'period' => $this->period($from, $to, $label),
            'scope' => ['Whole school', 'Staff with activity in the period'],
            'notes' => ['Sign-ins are recorded from Phase 14 onwards; earlier sign-ins are not in the activity log.'],
        ];
    }

    /** @return array<string, string> */
    public static function accountStates(): array
    {
        return [
            'membership:'.MembershipStatus::Active->value => 'Active account',
            'membership:'.MembershipStatus::Invited->value => 'Membership invited',
            'membership:'.MembershipStatus::Suspended->value => 'Suspended',
            'membership:'.MembershipStatus::Revoked->value => 'Access revoked',
            'account' => 'Account without membership',
            'invitation:pending' => 'Invitation pending',
            'invitation:expired' => 'Invitation expired',
            'none' => 'No account',
        ];
    }

    private static function accountLabel(string $state): string
    {
        return self::accountStates()[$state] ?? 'No account';
    }

    private function sums(array $rows, array $keys): array
    {
        return collect($keys)->mapWithKeys(fn ($k) => [$k => array_sum(array_column($rows, $k))])->all();
    }
}
