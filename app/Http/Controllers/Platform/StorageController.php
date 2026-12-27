<?php

namespace App\Http\Controllers\Platform;

use App\Enums\Subscriptions\AddonType;
use App\Http\Controllers\Controller;
use App\Models\Platform\School;
use App\Models\Storage\StoredFile;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Services\Subscriptions\EntitlementService;
use App\Support\PaginatedProps;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 13. Storage across schools (platform.subscriptions.view): what each school uses against the quota of its plan
 * and storage add-ons. Totals only, from the stored_files register; no file names or paths.
 */
class StorageController extends Controller
{
    public function __invoke(Request $request, EntitlementService $entitlements): Response
    {
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $search = trim((string) ($filters['search'] ?? ''));

        $schools = School::query()
            ->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->orderBy('name')->paginate(25, ['id', 'public_id', 'name'])->withQueryString();
        $ids = $schools->getCollection()->pluck('id');
        $usage = StoredFile::query()->whereIn('school_id', $ids)->current()
            ->selectRaw('school_id, COUNT(*) as files, COALESCE(SUM(size_bytes), 0) as bytes')->groupBy('school_id')->get()->keyBy('school_id');
        $subscriptions = SchoolSubscription::query()->whereIn('school_id', $ids)->with('plan')->get()->keyBy('school_id');
        $addons = SubscriptionAddon::query()->whereIn('school_id', $ids)->active()->where('type', AddonType::Storage->value)
            ->selectRaw('school_id, SUM(units) as mb')->groupBy('school_id')->pluck('mb', 'school_id');

        return Inertia::render('platform/storage/index', [
            'schools' => PaginatedProps::from($schools, function (School $s) use ($usage, $subscriptions, $addons, $entitlements) {
                $subscription = $subscriptions[$s->id] ?? null;
                $active = $subscription !== null && $entitlements->grantsAccess($subscription);
                $base = $subscription?->baseStorageMb();
                $addonMb = $active ? (int) ($addons[$s->id] ?? 0) : 0;
                // Same rule as SchoolStorageUsage::quotaBytes (Phase 13.1): no subscription or no storage configured for
                // the plan = not configured (uploads refused), never unlimited; add-ons only add to a configured base.
                $quotaMb = $base === null ? null : $base + $addonMb;
                $bytes = (int) ($usage[$s->id]->bytes ?? 0);

                return [
                    'id' => $s->public_id,
                    'name' => $s->name,
                    'plan' => $subscription?->plan?->name,
                    'subscriptionStatus' => $subscription?->status->value,
                    'files' => (int) ($usage[$s->id]->files ?? 0),
                    'usedBytes' => $bytes,
                    'baseMb' => $base,
                    'addonMb' => $addonMb,
                    'configured' => $quotaMb !== null,
                    'quotaBytes' => $quotaMb === null ? null : $quotaMb * 1024 * 1024,
                    'percent' => $quotaMb ? (int) min(100, floor($bytes * 100 / max(1, $quotaMb * 1024 * 1024))) : null,
                ];
            }),
            'totals' => [
                'files' => StoredFile::query()->current()->count(),
                'bytes' => (int) StoredFile::query()->current()->sum('size_bytes'),
            ],
            'filters' => ['search' => $search],
            'warningPercent' => (int) config('subscriptions.storage.warning_percent', 90),
        ]);
    }
}
