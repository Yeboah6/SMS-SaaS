<?php

namespace App\Services\Audit;

use App\Enums\Permission;
use App\Models\Audit\SchoolAuditLog;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Phase 14. The current school's activity log (school_audit_logs, written by AuditLogger) for audit.view. Entries are
 * read through the school scope, so another school's entries can never appear. Each entry belongs to a category by
 * its action; finance, inventory and subscription entries are shown only to users who hold the matching permission,
 * so the log never shows more than the user may already see elsewhere (a School Administrator does not see finance
 * entries, as it does not get the finance reports).
 */
class SchoolAuditTrail
{
    /**
     * Category => [label, action prefixes, permission needed besides audit.view (null: none)].
     *
     * @var array<string, array{0: string, 1: array<int, string>, 2: Permission|null}>
     */
    private const CATEGORIES = [
        'access' => ['Sign-in, accounts and roles', ['auth.', 'account.', 'invitation.', 'membership.', 'role.', 'staff.invited', 'staff.account_linked'], null],
        'people' => ['Students, parents and staff', ['students.', 'parents.', 'guardians.', 'staff.', 'teachers.', 'documents.'], null],
        'academics' => ['Academic structure', ['academic_year.', 'academic_term.', 'classes.', 'subjects.', 'timetable.', 'calendar.', 'promotions.', 'grading.'], null],
        'attendance' => ['Attendance', ['attendance.', 'staff_attendance.'], null],
        'assessment' => ['Examinations and results', ['examinations.', 'marks.', 'results.', 'report_cards.'], null],
        'finance' => ['School finance', ['finance.', 'fees.'], Permission::FinanceReportsView],
        'inventory' => ['Inventory', ['inventory.'], Permission::InventoryReportsView],
        'communication' => ['Communication and SMS', ['announcement.', 'communication.', 'sms.'], null],
        'school' => ['School set-up and settings', ['school.', 'onboarding.'], null],
        'subscription' => ['Subscription and billing', ['subscription.'], Permission::SubscriptionView],
        'exports' => ['Reports and downloads', ['reports.', 'audit.'], null],
    ];

    public function __construct(private readonly AuditPresenter $presenter) {}

    /**
     * Categories the user may see, for the filter.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function categories(User $user): array
    {
        return collect(self::CATEGORIES)->filter(fn (array $c) => $c[2] === null || $user->hasPermissionTo($c[2]->value))
            ->map(fn (array $c, string $key) => ['value' => $key, 'label' => $c[0]])->values()->all();
    }

    /**
     * Who appears in the log (for the "done by" filter), at most 200, by name.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function actors(): array
    {
        $ids = SchoolAuditLog::query()->whereNotNull('user_id')->distinct()->limit(200)->pluck('user_id');

        return User::query()->whereKey($ids)->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $u) => ['value' => (string) $u->getKey(), 'label' => $u->name])->all();
    }

    /**
     * @param  array<string, mixed>  $filters  q, category, actor, from, to
     * @return Builder<SchoolAuditLog>
     */
    public function query(User $user, array $filters): Builder
    {
        $term = trim((string) ($filters['q'] ?? ''));
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $term).'%';
        $hidden = collect(self::CATEGORIES)->filter(fn (array $c) => $c[2] !== null && ! $user->hasPermissionTo($c[2]->value))
            ->flatMap(fn (array $c) => $c[1])->values()->all();
        $prefixes = isset($filters['category']) && isset(self::CATEGORIES[$filters['category']]) ? self::CATEGORIES[$filters['category']][1] : null;

        return SchoolAuditLog::query()
            ->with('actor:id,name')
            ->when($hidden !== [], fn (Builder $q) => $q->where(fn (Builder $q) => collect($hidden)->each(fn (string $p) => $q->where('action', 'not like', self::prefix($p)))))
            ->when($prefixes !== null, fn (Builder $q) => $q->where(fn (Builder $q) => collect($prefixes)->each(fn (string $p) => $q->orWhere('action', 'like', self::prefix($p)))))
            ->when($filters['actor'] ?? null, fn (Builder $q, $id) => $q->where('user_id', (int) $id))
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('action', 'like', $like)
                ->orWhereIn('user_id', User::query()->select('id')->where('name', 'like', $like))))
            ->when($filters['from'] ?? null, fn (Builder $q, string $v) => $q->where('created_at', '>=', $v.' 00:00:00'))
            ->when($filters['to'] ?? null, fn (Builder $q, string $v) => $q->where('created_at', '<=', $v.' 23:59:59'))
            ->latest('id');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(User $user, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->query($user, $filters)->paginate($perPage)->withQueryString();
    }

    /**
     * @return array<string, mixed>
     */
    public function present(SchoolAuditLog $log): array
    {
        return $this->presenter->present($log) + ['category' => $this->categoryOf((string) $log->action)];
    }

    /**
     * Rows of a download, newest first like the screen, read in chunks. The caller checks the row limit first.
     *
     * @param  array<string, mixed>  $filters
     * @return array{headings: array<int, string>, rows: \Generator<int, array<int, string|null>>}
     */
    public function export(User $user, array $filters): array
    {
        $query = $this->query($user, $filters);

        return [
            'headings' => ['Date and time', 'Done by', 'Action', 'Category', 'Record', 'Details', 'IP address', 'Client'],
            'rows' => (function () use ($query) {
                foreach ($query->lazyByIdDesc(500, 'id') as $log) {
                    $row = $this->present($log);

                    yield [
                        $log->created_at?->format('Y-m-d H:i:s'), $row['actor']['name'] ?? 'System', $row['label'],
                        self::CATEGORIES[$row['category']][0] ?? 'Other', $row['target'],
                        collect($row['context'])->map(fn ($v, $k) => $k.': '.$v)->implode('; '), $row['ip'], $row['client'],
                    ];
                }
            })(),
        ];
    }

    public function count(User $user, array $filters): int
    {
        return $this->query($user, $filters)->reorder()->count(DB::raw('1'));
    }

    public function categoryOf(string $action): string
    {
        foreach (self::CATEGORIES as $key => [, $prefixes]) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($action, $prefix)) {
                    return $key;
                }
            }
        }

        return 'other';
    }

    /** LIKE pattern of an action prefix ("staff_attendance." must not also match "staffXattendance."). */
    private static function prefix(string $prefix): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix).'%';
    }
}
