<?php

namespace App\Services\Platform;

use App\Models\Platform\School;
use Illuminate\Database\Eloquent\Builder;

/** Server-side search, filtering and sorting for the school list. */
class SchoolDirectory
{
    private const SORTABLE = ['name', 'code', 'status', 'created_at'];

    /** Subscription filter groups: trial schools, paid (running) schools, schools waiting for a first payment. */
    public const SUBSCRIPTION_FILTERS = [
        'trial' => ['trial'],
        'paid' => ['active', 'past_due', 'grace_period'],
        'pending_payment' => ['pending_payment'],
    ];

    /**
     * @param  array{q?: string|null, status?: string|null, type?: string|null, onboarding?: string|null, subscription?: string|null, from?: string|null, to?: string|null, sort?: string|null, dir?: string|null}  $filters
     */
    public function query(array $filters): Builder
    {
        $term = trim((string) ($filters['q'] ?? ''));
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
        $sort = in_array($filters['sort'] ?? null, self::SORTABLE, true) ? $filters['sort'] : 'created_at';
        $direction = ($filters['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        return School::query()
            ->with(['primaryDomain', 'onboarding.selectedPlan', 'subscription.plan'])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', $like)
                ->orWhere('code', 'like', $like)
                ->orWhere('slug', 'like', $like)
                ->orWhere('email', 'like', $like)))
            ->when($filters['status'] ?? null, fn (Builder $q, string $v) => $q->where('status', $v))
            ->when($filters['type'] ?? null, fn (Builder $q, string $v) => $q->where('type', $v))
            ->when($filters['onboarding'] ?? null, fn (Builder $q, string $v) => $q->whereHas('onboarding', fn (Builder $q) => $q->where('status', $v)))
            ->when($filters['subscription'] ?? null, fn (Builder $q, string $v) => $q->whereHas('subscription', fn (Builder $q) => $q->whereIn('status', self::SUBSCRIPTION_FILTERS[$v] ?? [])))
            ->when($filters['from'] ?? null, fn (Builder $q, string $v) => $q->whereDate('created_at', '>=', $v))
            ->when($filters['to'] ?? null, fn (Builder $q, string $v) => $q->whereDate('created_at', '<=', $v))
            ->orderBy($sort, $direction)
            ->orderBy('id', $direction);
    }
}
