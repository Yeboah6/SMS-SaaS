<?php

use App\Enums\Payments\InvoiceStatus;
use App\Enums\Payments\PaymentStatus;
use App\Enums\SchoolRole;
use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\BillingActionType;
use App\Enums\Subscriptions\SubscriptionAddonStatus;
use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\Receipt;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\SubscriptionAddon;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\Payments\PaymentService;
use App\Services\Payments\PaymentVerificationService;
use App\Services\Subscriptions\AddonCatalogueService;
use App\Services\Subscriptions\AddonPurchaseService;
use App\Services\Subscriptions\BillingActionService;
use App\Services\Subscriptions\SmsWalletService;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

/*
 * Each payment purpose reaches the Phase 6 engine through PaymentOutcomeReceiver and is applied exactly once.
 */

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    configurePaymentProviders();
    foreach (['starter' => '300.00', 'standard' => '600.00'] as $code => $price) {
        pricePlan($code, $price);
    }
    $this->bright = $this->fixture['bright'];
    $this->accountant = schoolManager($this->bright, SchoolRole::Accountant);
    $this->manager = schoolManager($this->bright);
    $this->travelTo(now()->setDate(2027, 4, 1)->setTime(0, 0));
});

function smsTopUpAddon(): Addon
{
    return inPlatform(function () {
        $catalogue = app(AddonCatalogueService::class);
        $addon = $catalogue->create(subscriptionAdmin(), ['code' => 'sms-1000', 'name' => 'SMS 1000', 'type' => AddonType::SmsCredits->value, 'unit_quantity' => 1000]);
        $catalogue->setPrices(subscriptionAdmin(), $addon, ['one_time' => '95.00']);
        $catalogue->setActive(subscriptionAdmin(), $addon, true);
        foreach (SubscriptionPlan::all() as $plan) {
            $plan->addons()->syncWithoutDetaching([$addon->id]);
        }

        return $addon->refresh();
    });
}

function invoiceOfType($school, BillingActionType $type): Invoice
{
    return inPlatform(function () use ($school, $type) {
        $action = SubscriptionBillingAction::query()->forSchool($school)->where('type', $type->value)->latest('id')->firstOrFail();

        return Invoice::query()->where('subscription_billing_action_id', $action->id)->firstOrFail();
    });
}

it('credits a paid SMS top-up once, however many times the payment is verified', function () {
    activeSubscription($this->bright);
    $addon = smsTopUpAddon();
    inSchool($this->bright, fn () => app(AddonPurchaseService::class)->request($this->manager, $this->bright, $addon, 2));
    $invoice = invoiceOfType($this->bright, BillingActionType::AddonPurchase);

    expect($invoice->purpose->value)->toBe('sms_topup')->and($invoice->amount)->toBe('190.00');

    $payment = payInvoice($invoice, $this->accountant);
    // Webhook and the scheduler verify the same transaction again.
    inPlatform(fn () => app(PaymentVerificationService::class)->verifyPayment($payment, 'webhook'));
    inPlatform(fn () => app(PaymentVerificationService::class)->verifyPayment($payment, 'scheduler'));

    $breakdown = inPlatform(fn () => app(SmsWalletService::class)->breakdown($this->bright));
    expect($breakdown['purchased'])->toBe(2000)
        ->and($breakdown['balance'])->toBe(2000)
        ->and($payment->refresh()->status)->toBe(PaymentStatus::Successful)
        // One-time credits are consumed into the wallet on activation (Phase 6 marks the purchase expired).
        ->and(inPlatform(fn () => SubscriptionAddon::query()->sole()->status))->toBe(SubscriptionAddonStatus::Expired)
        ->and(inPlatform(fn () => SubscriptionAddon::query()->sole()->activated_at))->not->toBeNull()
        ->and(inPlatform(fn () => Receipt::query()->where('payment_id', $payment->id)->count()))->toBe(1);
});

it('applies a paid upgrade immediately and only once', function () {
    activeSubscription($this->bright);
    inSchool($this->bright, fn () => app(SubscriptionService::class)->requestUpgrade($this->manager, $this->bright, planByCode('standard')));
    $invoice = invoiceOfType($this->bright, BillingActionType::Upgrade);

    expect($invoice->purpose->value)->toBe('upgrade')->and(subscriptionOf($this->bright)->plan()->first()->code)->toBe('starter');

    $payment = payInvoice($invoice, $this->accountant);
    inPlatform(fn () => app(PaymentVerificationService::class)->verifyPayment($payment, 'webhook'));

    expect(subscriptionOf($this->bright)->plan()->first()->code)->toBe('standard')
        ->and($invoice->refresh()->status)->toBe(InvoiceStatus::Paid);
});

it('keeps money received for a withdrawn request but flags it for review instead of applying it', function () {
    activeSubscription($this->bright);
    $addon = smsTopUpAddon();
    inSchool($this->bright, fn () => app(AddonPurchaseService::class)->request($this->manager, $this->bright, $addon, 1));
    $invoice = invoiceOfType($this->bright, BillingActionType::AddonPurchase);

    providerApi(['api.paystack.co/transaction/initialize' => Http::response(paystackInitialized())]);
    inSchool($this->bright, fn () => app(PaymentService::class)->checkout($this->accountant, $invoice, 'paystack', null));
    // The request is withdrawn while the customer is still on the provider's checkout page, and they pay anyway.
    inPlatform(fn () => app(BillingActionService::class)->cancel(SubscriptionBillingAction::query()->findOrFail($invoice->subscription_billing_action_id), 'Withdrawn'));
    $payment = paymentOf($invoice);
    providerApi(['api.paystack.co/transaction/verify/*' => fn (ClientRequest $r) => Http::response(paystackTransaction(basename($r->url()), 9500))]);
    inPlatform(fn () => app(PaymentVerificationService::class)->verifyPayment($payment, 'webhook'));

    $payment = inPlatform(fn () => Payment::query()->findOrFail($payment->id));
    expect($payment->status)->toBe(PaymentStatus::Successful)
        ->and($payment->review_status)->toBe('review')
        ->and($payment->review_reason)->toStartWith('Paid but not applied')
        ->and($payment->fulfilled_at)->toBeNull()
        ->and(inPlatform(fn () => app(SmsWalletService::class)->balance($this->bright)))->toBe(0)
        ->and(inPlatform(fn () => Receipt::query()->where('payment_id', $payment->id)->count()))->toBe(1);
});
