<?php

use App\Enums\Payments\InvoiceStatus;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\BillingActionStatus;
use App\Enums\Subscriptions\FulfilmentStatus;
use App\Enums\Subscriptions\SubscriptionAddonStatus;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Payments\Invoice;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\Payments\PaymentService;
use App\Services\Subscriptions\AddonCatalogueService;
use App\Services\Subscriptions\AddonPurchaseService;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 13: add-on requests on top of the Phase 6/7 purchase flow (request -> invoice -> verified payment -> activation).
| One open request per add-on, a per-request maximum, withdrawal of unpaid requests, and the school's add-ons page.
| Payments are confirmed with the test outcome receiver or the mocked provider API; no real payment is made.
*/

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    seedPlans();
    pricePlan('starter', '300.00');
    $this->manager = schoolManager($this->bright);
    activeSubscription($this->bright);
    // Test-mode payment providers (their APIs are mocked per test). Set before any request: it resets scoped services.
    configurePaymentProviders();
});

function catalogueAddon(string $code, AddonType $type, ?int $units, array $prices, ?int $max = null): Addon
{
    return inPlatform(function () use ($code, $type, $units, $prices, $max) {
        $catalogue = app(AddonCatalogueService::class);
        $addon = $catalogue->create(subscriptionAdmin(), ['code' => $code, 'name' => ucfirst($code), 'type' => $type->value, 'unit_quantity' => $units, 'max_per_purchase' => $max]);
        $catalogue->setPrices(subscriptionAdmin(), $addon, $prices);
        $catalogue->setActive(subscriptionAdmin(), $addon, true);
        SubscriptionPlan::all()->each(fn ($plan) => $plan->addons()->syncWithoutDetaching([$addon->id]));

        return $addon->refresh();
    });
}

function requestAddon($test, Addon $addon, int $quantity = 1)
{
    return $test->actingAs($test->manager)->post(BRIGHT_SCHOOL.'/subscription/addons', ['addon' => $addon->public_id, 'quantity' => $quantity]);
}

function openPurchase($school): SubscriptionAddon
{
    return inSchool($school, fn () => SubscriptionAddon::query()->latest('id')->firstOrFail());
}

function actionOf(SubscriptionAddon $purchase): SubscriptionBillingAction
{
    return inPlatform(fn () => SubscriptionBillingAction::query()->findOrFail($purchase->billing_action_id));
}

it('allows one open request per add-on and a new one once it is paid', function () {
    $sms = catalogueAddon('sms-100', AddonType::SmsCredits, 100, ['one_time' => '12.00']);

    requestAddon($this, $sms)->assertSessionHasNoErrors();
    requestAddon($this, $sms)->assertSessionHasErrors('addon');
    expect(inSchool($this->bright, fn () => SubscriptionAddon::query()->count()))->toBe(1);

    confirmPayment(actionOf(openPurchase($this->bright)));
    requestAddon($this, $sms)->assertSessionHasNoErrors();
    expect(inSchool($this->bright, fn () => SubscriptionAddon::query()->count()))->toBe(2);
});

it('enforces the catalogue\'s most per request and the 1000 limit of the form', function () {
    $sms = catalogueAddon('sms-100', AddonType::SmsCredits, 100, ['one_time' => '12.00'], max: 5);

    requestAddon($this, $sms, 6)->assertSessionHasErrors('quantity');
    requestAddon($this, $sms, 1001)->assertSessionHasErrors('quantity');
    requestAddon($this, $sms, 5)->assertSessionHasNoErrors();
    expect(openPurchase($this->bright)->quantity)->toBe(5)->and(actionOf(openPurchase($this->bright))->amount)->toBe('60.00');
});

it('withdraws an unpaid request with its invoice, audited, but not a paid one, one being paid, or another school\'s', function () {
    $sms = catalogueAddon('sms-100', AddonType::SmsCredits, 100, ['one_time' => '12.00']);
    requestAddon($this, $sms)->assertSessionHasNoErrors();
    $purchase = openPurchase($this->bright);

    // Another school's member cannot see or withdraw it.
    $royalManager = schoolManager($this->royal);
    $this->actingAs($royalManager)->post(ROYAL_SCHOOL."/subscription/addons/{$purchase->public_id}/withdraw")->assertNotFound();
    // A member without subscription.manage cannot withdraw it.
    $this->actingAs(schoolManager($this->bright, SchoolRole::Accountant))->post(BRIGHT_SCHOOL."/subscription/addons/{$purchase->public_id}/withdraw")->assertForbidden();

    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL."/subscription/addons/{$purchase->public_id}/withdraw")->assertSessionHasNoErrors();

    $action = actionOf($purchase);
    $invoice = inPlatform(fn () => Invoice::query()->where('subscription_billing_action_id', $action->id)->sole());
    expect($purchase->refresh()->status)->toBe(SubscriptionAddonStatus::Cancelled)
        ->and($action->status)->toBe(BillingActionStatus::Cancelled)
        ->and($invoice->status)->toBe(InvoiceStatus::Cancelled)
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'subscription.addon_withdrawn')->count()))->toBe(1);

    // A new request is possible again; once paid it cannot be withdrawn.
    requestAddon($this, $sms)->assertSessionHasNoErrors();
    $paid = openPurchase($this->bright);
    confirmPayment(actionOf($paid));
    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL."/subscription/addons/{$paid->public_id}/withdraw")->assertSessionHasErrors('addon');
    // A one-time credit pack is fulfilled at once (credits in the wallet) and then ends; it is not cancelled.
    expect($paid->refresh()->status)->toBe(SubscriptionAddonStatus::Expired)
        ->and(smsWallet($this->bright)['purchased'])->toBe(100);

    // While a checkout is in progress the request cannot be withdrawn (the payment may still succeed).
    providerApi(['api.paystack.co/transaction/initialize' => Http::response(paystackInitialized())]);
    requestAddon($this, $sms)->assertSessionHasNoErrors();
    $paying = openPurchase($this->bright);
    $invoice = inPlatform(fn () => Invoice::query()->where('subscription_billing_action_id', $paying->billing_action_id)->sole());
    inSchool($this->bright, fn () => app(PaymentService::class)->checkout($this->manager, $invoice, 'paystack', null));
    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL."/subscription/addons/{$paying->public_id}/withdraw")->assertSessionHasErrors('addon');
    expect($paying->refresh()->status)->toBe(SubscriptionAddonStatus::PendingPayment);
});

it('refuses new add-ons while the subscription is suspended and buys only for the school of the address', function () {
    $sms = catalogueAddon('sms-100', AddonType::SmsCredits, 100, ['one_time' => '12.00']);

    // A school id in the request is ignored: the purchase is for the school of the address, and Royal has no subscription.
    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL.'/subscription/addons', ['addon' => $sms->public_id, 'quantity' => 1, 'school_id' => $this->royal->id])->assertSessionHasNoErrors();
    expect(inSchool($this->royal, fn () => SubscriptionAddon::query()->count()))->toBe(0);
    // Bright's manager is not a member of Royal Academy.
    $this->actingAs($this->manager)->post(ROYAL_SCHOOL.'/subscription/addons', ['addon' => $sms->public_id, 'quantity' => 1])->assertForbidden();

    confirmPayment(actionOf(openPurchase($this->bright)));
    inPlatform(fn () => app(SubscriptionService::class)->suspend(subscriptionAdmin(), $this->bright, 'Unpaid'));
    expect(fn () => inSchool($this->bright, fn () => app(AddonPurchaseService::class)->request($this->manager, $this->bright, $sms, 1)))
        ->toThrow(ValidationException::class);
});

it('adds capacity in blocks of 50 and storage only after payment, and a refund does not take them away', function () {
    $capacity = catalogueAddon('capacity-50', AddonType::StudentCapacity, 50, ['monthly' => '40.00']);
    $storage = catalogueAddon('storage-1gb', AddonType::Storage, 1024, ['monthly' => '15.00']);
    // Phase 13.1: storage add-ons add to a configured plan storage allowance (plans are seeded without one).
    configurePlanStorage('starter', 2048);
    $before = inPlatform(fn () => app(EntitlementService::class)->for($this->bright));

    requestAddon($this, $capacity, 2)->assertSessionHasNoErrors();
    $capacityPurchase = openPurchase($this->bright);
    requestAddon($this, $storage)->assertSessionHasNoErrors();
    $storagePurchase = openPurchase($this->bright);

    expect(inPlatform(fn () => app(EntitlementService::class)->for($this->bright))->studentCapacity())->toBe($before->studentCapacity());

    confirmPayment(actionOf($capacityPurchase));
    $invoice = inPlatform(fn () => Invoice::query()->where('subscription_billing_action_id', $storagePurchase->billing_action_id)->sole());
    $payment = payInvoice($invoice, $this->manager);

    $after = inPlatform(fn () => app(EntitlementService::class)->for($this->bright));
    expect($after->studentCapacity())->toBe($before->studentCapacity() + 100)
        ->and($after->toArray()['additionalStudentPlaces'])->toBe(100)
        ->and($storagePurchase->refresh()->status)->toBe(SubscriptionAddonStatus::Active);

    // A refund (mocked provider API) is recorded on the payment; the add-on stays until the platform removes it.
    providerApi(['api.paystack.co/refund' => fn (ClientRequest $r) => Http::response(['status' => true, 'message' => 'Refund queued', 'data' => ['id' => 5511, 'status' => 'processed']])]);
    $this->actingAs(makePlatformUser(PlatformRole::BillingAdministrator))->post("http://admin.platform.test/platform/billing/payments/{$payment->public_id}/refunds", ['amount' => (string) $payment->amount, 'reason' => 'Bought by mistake'])->assertSessionHas('success');
    expect($storagePurchase->refresh()->status)->toBe(SubscriptionAddonStatus::Active)
        ->and(inPlatform(fn () => app(EntitlementService::class)->for($this->bright))->storageQuotaMb())->toBe(2048 + 1024);
});

it('shows the school its own add-ons with payment and delivery state, and the platform every purchase', function () {
    $training = catalogueAddon('training-day', AddonType::Training, null, ['one_time' => '500.00']);
    requestAddon($this, $training, 2)->assertSessionHasNoErrors();
    $purchase = openPurchase($this->bright);
    // Paid through the checkout with the mocked provider API, so the purchase has a verified payment record.
    payInvoice(inPlatform(fn () => Invoice::query()->where('subscription_billing_action_id', $purchase->billing_action_id)->sole()), $this->manager);
    inPlatform(fn () => app(AddonPurchaseService::class)->updateFulfilment(subscriptionAdmin(), $this->bright, $purchase->refresh(), FulfilmentStatus::InProgress, 'Booked for 3 February'));

    $this->actingAs($this->manager)->get(BRIGHT_SCHOOL.'/addons')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('school/addons/index')
            ->has('purchases.data', 1)
            ->where('purchases.data.0.id', $purchase->public_id)
            ->where('purchases.data.0.status', 'active')
            ->where('purchases.data.0.fulfilmentStatus', 'in_progress')
            ->where('purchases.data.0.payment.status', 'successful')
            ->has('available'));

    $royalAdmin = schoolManager($this->royal);
    $this->actingAs($royalAdmin)->get(ROYAL_SCHOOL.'/addons')->assertOk()->assertInertia(fn (Assert $p) => $p->has('purchases.data', 0));

    $this->actingAs(makePlatformUser(PlatformRole::BillingAdministrator))->get('http://admin.platform.test/platform/addons/purchases')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('platform/addons/purchases')->has('purchases.data', 1)->where('purchases.data.0.school.name', $this->bright->name));
    $this->actingAs($this->manager)->get('http://admin.platform.test/platform/addons/purchases')->assertForbidden();
});
