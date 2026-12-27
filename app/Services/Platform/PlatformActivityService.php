<?php

namespace App\Services\Platform;

use App\Models\Audit\PlatformAuditLog;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Audit\AuditPresenter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reads the platform audit log for display. Secret-looking metadata keys and message contents are dropped again on the
 * way out (AuditPresenter, shared with the school activity log). Phase 14: more categories, actor and school
 * filters, the client (from the recorded user agent) and an export.
 */
class PlatformActivityService
{
    private const CATEGORIES = [
        'access' => ['platform.login'],
        'schools' => ['platform.school.'],
        'users' => ['platform.user.', 'platform.role.'],
        'support' => ['platform.support.'],
        'settings' => ['platform.settings.'],
        'subscriptions' => ['platform.subscription.', 'platform.plan.', 'platform.price.', 'platform.addon.'],
        // Phase 14
        'billing' => ['platform.payment.', 'platform.payments.', 'platform.billing.'],
        'sms' => ['platform.sms.', 'platform.storage.'],
        'school_fees' => ['platform.school_fees.'],
        'super_admin' => ['platform.super_admin.'],
        'exports' => ['platform.analytics.', 'platform.activity.'],
    ];

    public function __construct(private readonly AuditPresenter $presenter) {}

    /**
     * @return array<int, string>
     */
    public function categories(): array
    {
        return array_keys(self::CATEGORIES);
    }

    /**
     * People who appear in the platform log (for the "done by" filter), at most 200, by name.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function actors(): array
    {
        $ids = PlatformAuditLog::query()->whereNotNull('user_id')->distinct()->limit(200)->pluck('user_id');

        return User::query()->whereKey($ids)->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $u) => ['value' => (string) $u->getKey(), 'label' => $u->name])->all();
    }

    /**
     * Schools that appear in the platform log (for the school filter), at most 500, by name.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function schools(): array
    {
        $ids = PlatformAuditLog::query()->whereNotNull('school_id')->distinct()->limit(500)->pluck('school_id');

        return School::query()->withTrashed()->whereKey($ids)->orderBy('name')->get(['id', 'name', 'public_id'])
            ->map(fn (School $s) => ['value' => (string) $s->public_id, 'label' => $s->name])->all();
    }

    /**
     * @param  array{q?: string|null, category?: string|null, actor?: int|string|null, school?: string|null, from?: string|null, to?: string|null}  $filters
     * @return Builder<PlatformAuditLog>
     */
    public function query(array $filters): Builder
    {
        $term = trim((string) ($filters['q'] ?? ''));
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $term).'%';
        $prefixes = self::CATEGORIES[$filters['category'] ?? ''] ?? null;

        return PlatformAuditLog::query()
            ->with(['actor:id,name,email', 'school:id,name,public_id'])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('action', 'like', $like)
                ->orWhereHas('actor', fn (Builder $a) => $a->where('name', 'like', $like)->orWhere('email', 'like', $like))
                ->orWhereHas('school', fn (Builder $s) => $s->where('name', 'like', $like))))
            ->when($prefixes, fn (Builder $q, array $p) => $q->where(fn (Builder $q) => collect($p)->each(fn (string $prefix) => $q->orWhere('action', 'like', str_replace('_', '\_', $prefix).'%'))))
            ->when($filters['actor'] ?? null, fn (Builder $q, $id) => $q->where('user_id', (int) $id))
            ->when($filters['school'] ?? null, fn (Builder $q, string $publicId) => $q->whereHas('school', fn (Builder $s) => $s->where('public_id', $publicId)))
            ->when($filters['from'] ?? null, fn (Builder $q, string $v) => $q->whereDate('created_at', '>=', $v))
            ->when($filters['to'] ?? null, fn (Builder $q, string $v) => $q->whereDate('created_at', '<=', $v))
            ->latest('id');
    }

    /**
     * @param  array{q?: string|null, category?: string|null, actor?: int|string|null, school?: string|null, from?: string|null, to?: string|null}  $filters
     */
    public function paginate(array $filters, int $perPage = 25): LengthAwarePaginator
    {
        return $this->query($filters)->paginate($perPage)->withQueryString();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recent(int $limit): array
    {
        return PlatformAuditLog::query()->with(['actor:id,name,email', 'school:id,name,public_id'])->latest('id')->limit($limit)->get()
            ->map(fn (PlatformAuditLog $log): array => $this->present($log))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function present(PlatformAuditLog $log): array
    {
        return [
            'id' => $log->id,
            'action' => $log->action,
            'label' => $this->presenter->label($log->action),
            'actor' => $log->actor ? ['name' => $log->actor->name, 'email' => $log->actor->email] : null,
            'target' => $this->presenter->target($log->auditable_type, $log->auditable_id),
            'school' => $log->school ? ['name' => $log->school->name, 'publicId' => $log->school->public_id] : null,
            'context' => $this->presenter->context($log->metadata ?? []),
            'ip' => $log->ip_address,
            'client' => $this->presenter->client($log->user_agent),
            'at' => $log->created_at->toIso8601String(),
        ];
    }

    /**
     * Rows for an export of the filtered log (newest first), read in chunks.
     *
     * @return array{headings: array<int, string>, rows: \Generator<int, array<int, string|null>>}
     */
    public function export(array $filters): array
    {
        $query = $this->query($filters);

        return [
            'headings' => ['Date and time', 'Done by', 'Action', 'School', 'Record', 'Details', 'IP address', 'Client'],
            'rows' => (function () use ($query) {
                foreach ($query->lazyByIdDesc(500, 'id') as $log) {
                    $row = $this->present($log);

                    yield [
                        $log->created_at?->format('Y-m-d H:i:s'), $row['actor']['name'] ?? 'System', $row['label'], $row['school']['name'] ?? null, $row['target'],
                        collect($row['context'])->map(fn ($v, $k) => $k.': '.$v)->implode('; '), $row['ip'], $row['client'],
                    ];
                }
            })(),
        ];
    }
}
