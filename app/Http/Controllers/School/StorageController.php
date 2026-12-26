<?php

namespace App\Http\Controllers\School;

use App\Enums\Permission;
use App\Enums\Storage\StorageCategory;
use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Storage\StoredFile;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Subscriptions\AddonPurchasePresenter;
use App\Services\Subscriptions\SubscriptionPresenter;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 13. The school's file storage (storage.view): used against the quota of its plan and storage add-ons, by kind
 * of file. Totals only: no file names, paths or links are shown here, so the page reveals nothing about the documents
 * themselves.
 */
class StorageController extends Controller
{
    public function __invoke(Request $request, SchoolContext $context, SchoolStorageUsage $usage, SubscriptionPresenter $subscriptions, AddonPurchasePresenter $purchases): Response
    {
        $school = $context->schoolOrFail();
        $subscription = SchoolSubscription::query()->first();
        $canBuy = $subscription !== null && $subscription->status === SubscriptionStatus::Active && ! $subscription->cancel_at_period_end;

        return Inertia::render('school/storage/index', [
            'storage' => $usage->summary($school),
            // Recent uploads: kind, size, who and when. No file name, path or link (documents stay behind their own pages).
            'recent' => StoredFile::query()->with('uploader:id,name')->latest('id')->limit(10)->get()->map(fn (StoredFile $f) => [
                'id' => $f->id,
                'category' => StorageCategory::tryFrom($f->category)?->label() ?? $f->category,
                'bytes' => (int) $f->size_bytes,
                'uploadedBy' => $f->uploader?->name,
                'uploadedAt' => $f->created_at?->toIso8601String(),
                'removedAt' => $f->deleted_at?->toIso8601String(),
            ])->all(),
            'storageAddons' => $canBuy ? array_values(array_filter($subscriptions->purchasableAddons($subscription), fn (array $a) => $a['type'] === AddonType::Storage->value)) : [],
            'purchases' => $purchases->rows(SubscriptionAddon::query()->where('type', AddonType::Storage->value)->latest('id')->limit(10)->get()),
            'currency' => (string) config('subscriptions.currency'),
            'can' => [
                'buy' => $canBuy && $request->user()->can(Permission::SubscriptionManage->value),
                'withdraw' => $request->user()->can(Permission::SubscriptionManage->value),
                'pay' => $request->user()->can(Permission::SubscriptionPay->value),
            ],
        ]);
    }
}
