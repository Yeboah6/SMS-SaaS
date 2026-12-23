<?php

namespace App\Services\Platform;

use App\Models\Audit\PlatformAuditLog;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** Reads the platform audit log for display. Secret-looking metadata keys are dropped again on the way out. */
class PlatformActivityService
{
    private const CATEGORIES = [
        'access' => ['platform.login'],
        'schools' => ['platform.school.'],
        'users' => ['platform.user.', 'platform.role.'],
        'support' => ['platform.support.'],
        'settings' => ['platform.settings.'],
        'subscriptions' => ['platform.subscription.', 'platform.plan.', 'platform.price.', 'platform.addon.'],
    ];

    private const SECRET_KEYS = ['password', 'token', 'secret', 'hash', 'authorization'];

    /**
     * @return array<int, string>
     */
    public function categories(): array
    {
        return array_keys(self::CATEGORIES);
    }

    /**
     * @param  array{q?: string|null, category?: string|null, from?: string|null, to?: string|null}  $filters
     */
    public function paginate(array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $term = trim((string) ($filters['q'] ?? ''));
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
        $prefixes = self::CATEGORIES[$filters['category'] ?? ''] ?? null;

        return PlatformAuditLog::query()
            ->with(['actor:id,name,email', 'school:id,name,public_id'])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('action', 'like', $like)
                ->orWhereHas('actor', fn (Builder $a) => $a->where('name', 'like', $like)->orWhere('email', 'like', $like))
                ->orWhereHas('school', fn (Builder $s) => $s->where('name', 'like', $like))))
            ->when($prefixes, fn (Builder $q, array $p) => $q->where(fn (Builder $q) => collect($p)->each(fn (string $prefix) => $q->orWhere('action', 'like', $prefix.'%'))))
            ->when($filters['from'] ?? null, fn (Builder $q, string $v) => $q->whereDate('created_at', '>=', $v))
            ->when($filters['to'] ?? null, fn (Builder $q, string $v) => $q->whereDate('created_at', '<=', $v))
            ->latest('id')
            ->paginate($perPage)
            ->withQueryString();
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
            'label' => Str::of($log->action)->after('platform.')->replace(['.', '_'], ' ')->ucfirst()->toString(),
            'actor' => $log->actor ? ['name' => $log->actor->name, 'email' => $log->actor->email] : null,
            'target' => $log->auditable_type ? class_basename($log->auditable_type).' #'.$log->auditable_id : null,
            'school' => $log->school ? ['name' => $log->school->name, 'publicId' => $log->school->public_id] : null,
            'context' => $this->context($log->metadata ?? []),
            'ip' => $log->ip_address,
            'at' => $log->created_at->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, string>
     */
    private function context(array $metadata): array
    {
        $context = [];

        foreach ($metadata as $key => $value) {
            if (is_string($key) && collect(self::SECRET_KEYS)->contains(fn (string $secret) => str_contains(strtolower($key), $secret))) {
                continue;
            }

            $context[$key] = is_array($value) ? implode(', ', array_map('strval', array_filter($value, 'is_scalar'))) : (string) ($value ?? '');
        }

        return $context;
    }
}
