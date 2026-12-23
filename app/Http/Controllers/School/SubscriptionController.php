<?php

namespace App\Http\Controllers\School;

use App\Enums\Subscriptions\BillingFrequency;
use App\Http\Controllers\Controller;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionChange;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\Payments\PaymentService;
use App\Services\Subscriptions\AddonPurchaseService;
use App\Services\Subscriptions\SubscriptionPresenter;
use App\Services\Subscriptions\SubscriptionService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The school's own subscription. The school always comes from the tenant context (the host), never from input, and every
 * request goes through the subscription services. Schools cannot set prices, capacities or any commercial terms.
 */
class SubscriptionController extends Controller
{
    public function __construct(private readonly SchoolContext $context) {}

    public function show(Request $request, SubscriptionPresenter $presenter, PaymentService $payments): Response
    {
        $school = $this->context->schoolOrFail();
        Gate::authorize('view', [SchoolSubscription::class, $school]);
        $subscription = SchoolSubscription::query()->with(['school', 'plan.features'])->first();

        return Inertia::render('school/subscription/index', [
            ...($subscription ? $presenter->details($subscription, 20) : $presenter->none($school)),
            'plans' => $presenter->selectablePlans(false),
            'purchasableAddons' => $subscription ? $presenter->purchasableAddons($subscription) : [],
            'trialDays' => (int) config('subscriptions.trial.days'),
            'trialAvailable' => $subscription === null,
            'paymentsAvailable' => $payments->paymentsAvailable($school->currency ?: 'GHS'),
            'can' => ['manage' => $request->user()->can('manage', [SchoolSubscription::class, $school])],
        ]);
    }

    public function startTrial(Request $request, SubscriptionService $service): RedirectResponse
    {
        $data = $request->validate(['plan' => ['required', 'string']]);
        $service->startTrial($request->user(), $this->context->schoolOrFail(), $this->plan($data['plan']));

        return back()->with('success', 'Your free trial has started');
    }

    public function subscribe(Request $request, SubscriptionService $service): RedirectResponse
    {
        $data = $request->validate(['plan' => ['required', 'string'], 'billing_frequency' => ['required', Rule::in(BillingFrequency::values())]]);
        // Only plan and frequency are read: amounts and terms are never taken from the browser.
        $action = $service->subscribe($request->user(), $this->context->schoolOrFail(), $this->plan($data['plan']), BillingFrequency::from($data['billing_frequency']));

        return back()->with('success', "Payment request {$action->reference} created for {$action->currency} {$action->amount}.");
    }

    public function upgrade(Request $request, SubscriptionService $service): RedirectResponse
    {
        $data = $request->validate(['plan' => ['required', 'string']]);
        $change = $service->requestUpgrade($request->user(), $this->context->schoolOrFail(), $this->plan($data['plan']));

        return back()->with('success', $change->status->value === 'applied' ? 'Plan upgraded' : "Upgrade requested: {$change->currency} {$change->prorated_amount} is due");
    }

    public function downgrade(Request $request, SubscriptionService $service): RedirectResponse
    {
        $data = $request->validate(['plan' => ['required', 'string']]);
        $service->scheduleDowngrade($request->user(), $this->context->schoolOrFail(), $this->plan($data['plan']));

        return back()->with('success', 'Downgrade scheduled for the next renewal');
    }

    public function cancelChange(Request $request, SubscriptionChange $change, SubscriptionService $service): RedirectResponse
    {
        $service->cancelChange($request->user(), $this->context->schoolOrFail(), $change);

        return back()->with('success', 'Plan change cancelled');
    }

    public function cancel(Request $request, SubscriptionService $service): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $service->cancel($request->user(), $this->context->schoolOrFail(), $data['reason']);

        return back()->with('success', 'Cancellation recorded');
    }

    public function purchaseAddon(Request $request, AddonPurchaseService $purchases): RedirectResponse
    {
        $data = $request->validate(['addon' => ['required', 'string'], 'quantity' => ['required', 'integer', 'min:1', 'max:1000']]);
        $addon = Addon::query()->where('public_id', $data['addon'])->firstOrFail();
        $purchase = $purchases->request($request->user(), $this->context->schoolOrFail(), $addon, (int) $data['quantity']);

        return back()->with('success', "Add-on requested: {$purchase->currency} {$purchase->amount} is due");
    }

    private function plan(string $publicId): SubscriptionPlan
    {
        return SubscriptionPlan::query()->where('public_id', $publicId)->firstOrFail();
    }
}
