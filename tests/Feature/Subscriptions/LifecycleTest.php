<?php

use App\Enums\Subscriptions\BillingActionStatus;
use App\Enums\Subscriptions\BillingActionType;
use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Exceptions\Subscriptions\PaymentOutcomeRejected;
use App\Models\Academic\AcademicYear;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionEvent;
use App\Models\Subscriptions\SubscriptionPeriod;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\SubscriptionProcessor;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    pricePlan('starter', '450.00', '1700.00');
    pricePlan('standard', '600.00', '2300.00');
    $this->school = $this->fixture['bright'];
    $this->manager = schoolManager($this->school);
    $this->service = app(SubscriptionService::class);
    $this->processor = app(SubscriptionProcessor::class);
    $this->travelTo(now()->setDate(2027, 1, 10)->setTime(9, 0));
});

function pendingRenewal($school): ?SubscriptionBillingAction
{
    return inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($school)->where('type', 'renewal')->where('status', 'pending')->latest('id')->first());
}

it('creates a pending paid subscription that grants nothing until payment is confirmed', function () {
    $action = inSchool($this->school, fn () => $this->service->subscribe($this->manager, $this->school, planByCode('starter'), BillingFrequency::Monthly));

    expect($action->type)->toBe(BillingActionType::NewSubscription)
        ->and($action->amount)->toBe('450.00')
        ->and($action->status)->toBe(BillingActionStatus::Pending)
        ->and(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::PendingPayment)
        ->and(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->grantsAccess)->toBeFalse();
});

it('activates only through a verified payment confirmation and sets the billing period', function (BillingFrequency $frequency, string $amount, string $end) {
    $action = inSchool($this->school, fn () => $this->service->subscribe($this->manager, $this->school, planByCode('starter'), $frequency));
    expect($action->amount)->toBe($amount);

    confirmPayment($action);
    $subscription = subscriptionOf($this->school);

    expect($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->billing_frequency)->toBe($frequency)
        ->and($subscription->current_period_start->toDateString())->toBe('2027-01-10')
        ->and($subscription->current_period_end->toDateString())->toBe($end)
        ->and($subscription->price_amount)->toBe($amount)
        ->and(inPlatform(fn () => SubscriptionPeriod::query()->forSchool($this->school)->where('kind', 'paid')->count()))->toBe(1);
})->with([
    'monthly' => [BillingFrequency::Monthly, '450.00', '2027-02-10'],
    'termly (4 months, independent of the academic calendar)' => [BillingFrequency::Termly, '1700.00', '2027-05-10'],
    'annual (10% discount)' => [BillingFrequency::Annual, '4860.00', '2028-01-10'],
]);

it('converts a trial to a paid subscription on payment', function () {
    inSchool($this->school, fn () => $this->service->startTrial($this->manager, $this->school, planByCode('standard')));
    $action = inSchool($this->school, fn () => $this->service->subscribe($this->manager, $this->school, planByCode('starter'), BillingFrequency::Monthly));

    expect(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::Trial);

    confirmPayment($action);
    $subscription = subscriptionOf($this->school);

    expect($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->plan_snapshot['code'])->toBe('starter')
        ->and($subscription->trial_started_at)->not->toBeNull();
});

it('rejects payments with the wrong amount or currency, and second payments, without changing anything', function () {
    $action = inSchool($this->school, fn () => $this->service->subscribe($this->manager, $this->school, planByCode('starter'), BillingFrequency::Monthly));

    expect(fn () => confirmPayment($action, '1.00'))->toThrow(PaymentOutcomeRejected::class)
        ->and(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::PendingPayment);

    confirmPayment($action, reference: 'PAY-1');
    $period = subscriptionOf($this->school)->current_period_end;

    // The same verified payment delivered again is ignored; a different payment for the same action is refused.
    confirmPayment($action, reference: 'PAY-1');
    expect(fn () => confirmPayment($action, reference: 'PAY-2'))->toThrow(PaymentOutcomeRejected::class)
        ->and(subscriptionOf($this->school)->current_period_end->equalTo($period))->toBeTrue()
        ->and(inPlatform(fn () => SubscriptionPeriod::query()->forSchool($this->school)->count()))->toBe(1);
});

it('raises the renewal ahead of time and renews at the period end once paid', function () {
    activeSubscription($this->school);
    $this->travelTo(now()->setDate(2027, 2, 4));

    expect($this->processor->run(['renewals'])['renewals'])->toBe(1)
        ->and($this->processor->run(['renewals'])['renewals'])->toBe(0);

    $renewal = pendingRenewal($this->school);
    expect($renewal->amount)->toBe('450.00');
    confirmPayment($renewal);

    expect(subscriptionOf($this->school)->current_period_end->toDateString())->toBe('2027-02-10');

    $this->travelTo(now()->setDate(2027, 2, 10)->setTime(10, 0));
    $this->processor->run();
    $this->processor->run();
    $subscription = subscriptionOf($this->school);

    expect($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->current_period_start->toDateString())->toBe('2027-02-10')
        ->and($subscription->current_period_end->toDateString())->toBe('2027-03-10')
        ->and(inPlatform(fn () => SubscriptionPeriod::query()->forSchool($this->school)->count()))->toBe(2);
});

it('marks a failed renewal past due, starts a seven-day grace period once and expires it', function () {
    activeSubscription($this->school);
    $this->travelTo(now()->setDate(2027, 2, 5));
    $this->processor->run();
    $renewal = pendingRenewal($this->school);

    failPayment($renewal, 'evt-1');
    failPayment($renewal, 'evt-1');
    $subscription = subscriptionOf($this->school);

    expect($subscription->status)->toBe(SubscriptionStatus::PastDue)
        ->and($subscription->grace_ends_at->toDateString())->toBe('2027-02-17')
        ->and(inPlatform(fn () => SubscriptionEvent::query()->forSchool($this->school)->where('type', 'payment_failed')->count()))->toBe(1);

    // A second failure never extends the grace period.
    $this->travelTo(now()->setDate(2027, 2, 9));
    failPayment($renewal, 'evt-2');
    expect(subscriptionOf($this->school)->grace_ends_at->toDateString())->toBe('2027-02-17');

    $this->travelTo(now()->setDate(2027, 2, 11));
    $this->processor->run();
    expect(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::GracePeriod)
        ->and(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->grantsAccess)->toBeTrue();

    $this->travelTo(now()->setDate(2027, 2, 17)->setTime(10, 0));
    $this->processor->run();
    $subscription = subscriptionOf($this->school);

    expect($subscription->status)->toBe(SubscriptionStatus::Expired)
        ->and(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->grantsAccess)->toBeFalse()
        ->and($renewal->refresh()->status)->toBe(BillingActionStatus::Cancelled)
        ->and($this->manager->notifications()->where('data->event', 'grace_started')->count())->toBe(1);
});

it('renews from the original period end when a renewal is paid during grace', function () {
    activeSubscription($this->school);
    $this->travelTo(now()->setDate(2027, 2, 5));
    $this->processor->run();
    $this->travelTo(now()->setDate(2027, 2, 12));
    $this->processor->run();
    expect(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::GracePeriod);

    confirmPayment(pendingRenewal($this->school));
    $subscription = subscriptionOf($this->school);

    expect($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->current_period_start->toDateString())->toBe('2027-02-10')
        ->and($subscription->current_period_end->toDateString())->toBe('2027-03-10')
        ->and($subscription->grace_ends_at)->toBeNull();
});

it('keeps a cancelled paid subscription until the end of the paid period and keeps the school data', function () {
    activeSubscription($this->school);

    expect(fn () => inSchool($this->school, fn () => $this->service->cancel($this->manager, $this->school, 'no')))->toThrow(ValidationException::class);

    inSchool($this->school, fn () => $this->service->cancel($this->manager, $this->school, 'Moving to another system'));
    $subscription = subscriptionOf($this->school);

    expect($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->cancel_at_period_end)->toBeTrue()
        ->and($subscription->cancellation_reason)->toBe('Moving to another system');

    $this->travelTo(now()->setDate(2027, 2, 5));
    $this->processor->run();
    expect(pendingRenewal($this->school))->toBeNull();

    $this->travelTo(now()->setDate(2027, 2, 10)->setTime(10, 0));
    $this->processor->run();

    expect(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::Cancelled)
        ->and(inPlatform(fn () => AcademicYear::query()->forSchool($this->school)->count()))->toBe(1)
        ->and($this->school->refresh()->exists)->toBeTrue();
});

it('reactivates an expired subscription only after payment, with a new period from the payment date', function () {
    inSchool($this->school, fn () => $this->service->startTrial($this->manager, $this->school, planByCode('starter')));
    $this->travel(15)->days();
    $this->processor->run();

    $action = inSchool($this->school, fn () => $this->service->subscribe($this->manager, $this->school, planByCode('standard'), BillingFrequency::Monthly));
    expect($action->type)->toBe(BillingActionType::Reactivation)
        ->and(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::Expired);

    confirmPayment($action);
    $subscription = subscriptionOf($this->school);

    expect($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($subscription->plan_snapshot['code'])->toBe('standard')
        ->and($subscription->current_period_start->isToday())->toBeTrue()
        ->and(inPlatform(fn () => SubscriptionEvent::query()->forSchool($this->school)->where('type', 'reactivated')->count()))->toBe(1);
});

it('suspends and restores a subscription (platform only) and records the history', function () {
    activeSubscription($this->school);
    $admin = subscriptionAdmin();

    expect(fn () => inSchool($this->school, fn () => $this->service->suspend($this->manager, $this->school, 'Policy breach')))
        ->toThrow(AuthorizationException::class);

    inPlatform(fn () => $this->service->suspend($admin, $this->school, 'Policy breach'));
    expect(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::Suspended)
        ->and(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->grantsAccess)->toBeFalse();

    inPlatform(fn () => $this->service->unsuspend($admin, $this->school));
    expect(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::Active);

    $types = inPlatform(fn () => SubscriptionEvent::query()->forSchool($this->school)->orderBy('id')->pluck('type')->map->value->all());
    expect($types)->toContain('created', 'payment_requested', 'activated', 'suspended', 'unsuspended');
});
