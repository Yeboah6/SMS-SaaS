<?php

use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Enums\Subscriptions\BillingFrequency;
use App\Exceptions\Tenancy\TenantViolationException;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\SubscriptionProcessor;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    pricePlan('starter', '300.00');
    pricePlan('standard', '600.00');
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    $this->brightManager = schoolManager($this->bright);
    $this->service = app(SubscriptionService::class);
});

it('never lets a school read or change another school\'s subscription', function () {
    activeSubscription($this->royal);

    expect(fn () => inSchool($this->bright, fn () => $this->service->cancel($this->brightManager, $this->royal, 'Not ours at all')))->toThrow(AuthorizationException::class)
        ->and(fn () => inSchool($this->bright, fn () => app(EntitlementService::class)->for($this->royal)))->toThrow(TenantViolationException::class)
        ->and(inSchool($this->bright, fn () => SchoolSubscription::query()->count()))->toBe(0)
        ->and(inSchool($this->bright, fn () => SubscriptionBillingAction::query()->count()))->toBe(0);
});

it('rejects subscription changes by members without subscription.manage', function () {
    $teacher = schoolManager($this->bright, SchoolRole::Teacher);
    $administrator = schoolManager($this->bright, SchoolRole::SchoolAdministrator);

    expect(fn () => inSchool($this->bright, fn () => $this->service->startTrial($teacher, $this->bright, planByCode('starter'))))->toThrow(AuthorizationException::class)
        ->and(fn () => inSchool($this->bright, fn () => $this->service->startTrial($administrator, $this->bright, planByCode('starter'))))->toThrow(AuthorizationException::class)
        ->and(subscriptionOf($this->bright))->toBeNull();
});

it('rejects platform subscription actions without the platform permission', function () {
    $support = makePlatformUser(PlatformRole::SupportAdministrator);
    $sales = makePlatformUser(PlatformRole::SalesAdministrator);

    expect(fn () => inPlatform(fn () => $this->service->startTrial($support, $this->bright, planByCode('starter'))))->toThrow(AuthorizationException::class)
        ->and(fn () => inPlatform(fn () => $this->service->startTrial($sales, $this->bright, planByCode('starter'))))->toThrow(AuthorizationException::class);
});

it('does not let a school set prices, capacity or other commercial terms', function () {
    $action = inSchool($this->bright, fn () => $this->service->subscribe($this->brightManager, $this->bright, planByCode('starter'), BillingFrequency::Monthly, ['price' => '1.00', 'student_capacity' => 99999]));

    expect($action->amount)->toBe('300.00')
        ->and(subscriptionOf($this->bright)->student_capacity_override)->toBeNull();
});

it('requires billing permission to set a negotiated Enterprise price', function () {
    $saas = makePlatformUser(PlatformRole::SaasAdministrator);

    expect(fn () => inPlatform(fn () => $this->service->subscribe($saas, $this->bright, planByCode('enterprise'), BillingFrequency::Annual, ['student_capacity' => 3000, 'price' => '50000'])))
        ->toThrow(AuthorizationException::class);

    $action = inPlatform(fn () => $this->service->subscribe(subscriptionAdmin(), $this->bright, planByCode('enterprise'), BillingFrequency::Annual, ['student_capacity' => 3000, 'price' => '50000']));
    expect($action->amount)->toBe('50000.00');
});

it('exposes no route that can confirm a payment or activate a subscription', function () {
    $routes = collect(Route::getRoutes()->getRoutes());

    // Phase 6 had no payment routes at all. Phase 7 added exactly these, all of which go through provider verification
    // (or only read, refund or re-queue); none sets a payment or billing action as paid. Any new route matching the
    // pattern must be reviewed and added here deliberately.
    // Phase 11, reviewed: the school/finance routes are the school's own fee payments (fee_payments, fee_checkouts),
    // never SaaS payments, billing actions or subscriptions. A counter payment records money the school received in
    // person (the online method cannot be chosen); an online checkout is only started here and is confirmed solely by
    // provider verification (return, refresh, webhook); reverse and refund only take money off.
    // Phase 11.1, reviewed: refunds/{refund}/confirm records that the provider returned the money of a school-fee refund
    // (it takes money off a fee payment, never marks anything paid), and refunds/{refund}/cancel withdraws a refund that
    // was never made. Neither touches SaaS payments, refunds or subscriptions.
    // Phase 12, reviewed: the parent portal starts a school-fee checkout for the guardian's own linked child through
    // FeeCheckoutService (provider-hosted, the same verification as school/finance/online-payments), and return and
    // refresh only ask the provider; the receipt routes are read-only PDFs of the member's own receipts. None of them
    // marks anything paid or touches SaaS payments, billing actions or subscriptions.
    // Phase 13, reviewed: webhooks/sms/{provider} receives SMS delivery reports, verified with the SMS provider's own
    // webhook secret. It only sets the delivery status of a text already sent and, when the platform policy says so,
    // returns the credits that text was charged (once). It never confirms a payment, credits purchased SMS, or touches
    // billing actions, invoices or subscriptions.
    expect($routes->filter(fn ($r) => preg_match('/payment|paid|webhook|billing-action/i', $r->uri()))->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri())->sort()->values()->all())->toBe([
        'GET|HEAD platform/billing/payments',
        'GET|HEAD platform/billing/payments/{payment}',
        'GET|HEAD portal/children/{student}/receipts/{payment}',
        'GET|HEAD portal/my/receipts/{payment}',
        'GET|HEAD portal/payments/{checkout}',
        'GET|HEAD portal/payments/{checkout}/return',
        'GET|HEAD school/billing/payments/{payment}',
        'GET|HEAD school/billing/payments/{payment}/return',
        'GET|HEAD school/finance/online-payments',
        'GET|HEAD school/finance/online-payments/create',
        'GET|HEAD school/finance/online-payments/{checkout}',
        'GET|HEAD school/finance/online-payments/{checkout}/return',
        'GET|HEAD school/finance/payments',
        'GET|HEAD school/finance/payments/create',
        'GET|HEAD school/finance/payments/{payment}',
        'GET|HEAD school/finance/payments/{payment}/receipt',
        'POST platform/billing/payments/{payment}/refunds',
        'POST platform/billing/payments/{payment}/resolve',
        'POST platform/billing/payments/{payment}/verify',
        'POST platform/billing/webhook-events/{event}/retry',
        'POST portal/children/{student}/payments',
        'POST portal/payments/{checkout}/refresh',
        'POST school/billing/payments/{payment}/refresh',
        'POST school/finance/online-payments',
        'POST school/finance/online-payments/{checkout}/refresh',
        'POST school/finance/payments',
        'POST school/finance/payments/{payment}/refunds',
        'POST school/finance/payments/{payment}/refunds/{refund}/cancel',
        'POST school/finance/payments/{payment}/refunds/{refund}/confirm',
        'POST school/finance/payments/{payment}/reverse',
        'POST webhooks/payments/{provider}',
        'POST webhooks/sms/{provider}',
    ])
        ->and($routes->filter(fn ($r) => str_contains((string) $r->getActionName(), 'PaymentOutcome'))->count())->toBe(0);
});

it('ignores a duplicate failed-payment event', function () {
    activeSubscription($this->bright);
    $this->travel(27)->days();
    app(SubscriptionProcessor::class)->run();
    $renewal = inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->bright)->where('type', 'renewal')->firstOrFail());

    failPayment($renewal, 'evt-9');
    failPayment($renewal, 'evt-9');

    expect($renewal->refresh()->failure_count)->toBe(1);
});
