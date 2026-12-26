<?php

namespace App\Http\Controllers\School;

use App\Enums\Permission;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Subscriptions\AddonPurchasePresenter;
use App\Services\Subscriptions\AddonPurchaseService;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\SubscriptionPresenter;
use App\Services\Tenancy\SchoolContext;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 13. The school's add-ons (subscription.view): what it can buy on its plan, what it bought, the payment state
 * of each request and what is in force now. Buying goes through the Phase 6 request (subscription.manage) and the
 * Phase 7 invoice (subscription.pay); an add-on counts only after the provider confirmed the payment.
 */
class AddonController extends Controller
{
    public function __construct(private readonly SchoolContext $context) {}

    public function index(Request $request, SubscriptionPresenter $subscriptions, AddonPurchasePresenter $purchases, EntitlementService $entitlements, SchoolStorageUsage $storage): Response
    {
        $school = $this->context->schoolOrFail();
        $user = $request->user();
        $subscription = SchoolSubscription::query()->with('plan')->first();
        $canBuy = $subscription !== null && $subscription->status === SubscriptionStatus::Active && ! $subscription->cancel_at_period_end;
        $page = SubscriptionAddon::query()->latest('id')->paginate(20)->withQueryString();

        return Inertia::render('school/addons/index', [
            'subscription' => $subscription ? ['plan' => $subscription->plan?->name, 'status' => $subscription->status->value, 'canBuy' => $canBuy] : null,
            'available' => $canBuy ? $subscriptions->purchasableAddons($subscription) : [],
            'purchases' => ['data' => $purchases->rows($page->getCollection())] + PaginatedProps::from($page, fn () => null),
            'entitlements' => $entitlements->for($school)->toArray(),
            'storage' => $storage->summary($school),
            'currency' => (string) config('subscriptions.currency'),
            'can' => [
                'buy' => $canBuy && $user->can(Permission::SubscriptionManage->value),
                'withdraw' => $user->can(Permission::SubscriptionManage->value),
                'pay' => $user->can(Permission::SubscriptionPay->value),
            ],
        ]);
    }

    public function withdraw(Request $request, SubscriptionAddon $purchase, AddonPurchaseService $service): RedirectResponse
    {
        $service->withdraw($request->user(), $this->context->schoolOrFail(), $purchase);

        return back()->with('success', 'Request withdrawn. Its invoice is cancelled.');
    }
}
