<?php

use App\Enums\Subscriptions\BillingActionType;
use App\Enums\Subscriptions\SubscriptionChangeStatus;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Exceptions\Subscriptions\PaymentOutcomeRejected;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionChange;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\SubscriptionProcessor;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    pricePlan('starter', '300.00');
    pricePlan('standard', '600.00');
    pricePlan('professional', '900.00');
    $this->school = $this->fixture['bright'];
    $this->manager = schoolManager($this->school);
    $this->service = app(SubscriptionService::class);
    $this->travelTo(now()->setDate(2027, 4, 1)->setTime(0, 0));
});

it('quotes an upgrade from the remaining time and applies it only after payment', function () {
    activeSubscription($this->school); // 1 April - 1 May (30 days)
    $this->travelTo(now()->setDate(2027, 4, 16)); // 15 of 30 days left

    $change = inSchool($this->school, fn () => $this->service->requestUpgrade($this->manager, $this->school, planByCode('standard')));

    expect($change->status)->toBe(SubscriptionChangeStatus::PendingPayment)
        ->and($change->prorated_amount)->toBe('150.00')
        ->and($change->proration['remaining_fraction'])->toBe('0.5000000000')
        ->and(subscriptionOf($this->school)->plan_snapshot['code'])->toBe('starter')
        ->and(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->studentCapacity())->toBe(200);

    $action = inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->school)->where('type', BillingActionType::Upgrade->value)->first());
    expect($action->amount)->toBe('150.00')->and($action->expires_at->toDateString())->toBe('2027-05-01');

    confirmPayment($action);
    $subscription = subscriptionOf($this->school);

    expect($subscription->plan_snapshot['code'])->toBe('standard')
        ->and($subscription->price_amount)->toBe('600.00')
        ->and($subscription->current_period_end->toDateString())->toBe('2027-05-01')
        ->and($change->refresh()->status)->toBe(SubscriptionChangeStatus::Applied)
        ->and(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->studentCapacity())->toBe(500);
});

it('rounds prorated amounts half-up to two decimals', function () {
    activeSubscription($this->school);
    $this->travelTo(now()->setDate(2027, 4, 21)->setTime(0, 0)); // 10 of 30 days left: 300 x 1/3 = 99.99999 -> 100.00

    $change = inSchool($this->school, fn () => $this->service->requestUpgrade($this->manager, $this->school, planByCode('standard')));

    expect($change->prorated_amount)->toBe('100.00');
});

it('upgrades a trial immediately and free of charge', function () {
    inSchool($this->school, fn () => $this->service->startTrial($this->manager, $this->school, planByCode('starter')));
    $change = inSchool($this->school, fn () => $this->service->requestUpgrade($this->manager, $this->school, planByCode('professional')));

    expect($change->status)->toBe(SubscriptionChangeStatus::Applied)
        ->and(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::Trial)
        ->and(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->studentCapacity())->toBe(1000)
        ->and(inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->school)->count()))->toBe(0);
});

it('refuses an expired upgrade quote after the period ends', function () {
    activeSubscription($this->school);
    $this->travelTo(now()->setDate(2027, 4, 16));
    inSchool($this->school, fn () => $this->service->requestUpgrade($this->manager, $this->school, planByCode('standard')));
    $action = inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->school)->where('type', 'upgrade')->first());

    $this->travelTo(now()->setDate(2027, 5, 2));
    app(SubscriptionProcessor::class)->run();

    expect(fn () => confirmPayment($action))->toThrow(PaymentOutcomeRejected::class)
        ->and(subscriptionOf($this->school)->plan_snapshot['code'])->toBe('starter');
});

it('schedules a downgrade for the next renewal and bills the renewal at the lower plan', function () {
    activeSubscription($this->school, 'professional');
    $change = inSchool($this->school, fn () => $this->service->scheduleDowngrade($this->manager, $this->school, planByCode('starter')));

    expect($change->status)->toBe(SubscriptionChangeStatus::Scheduled)
        ->and($change->effective_at->toDateString())->toBe('2027-05-01')
        ->and(subscriptionOf($this->school)->plan_snapshot['code'])->toBe('professional');

    $this->travelTo(now()->setDate(2027, 4, 26));
    app(SubscriptionProcessor::class)->run();
    $renewal = inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->school)->where('type', 'renewal')->where('status', 'pending')->first());
    expect($renewal->amount)->toBe('300.00');

    confirmPayment($renewal);
    $this->travelTo(now()->setDate(2027, 5, 1)->setTime(1, 0));
    app(SubscriptionProcessor::class)->run();

    expect(subscriptionOf($this->school)->plan_snapshot['code'])->toBe('starter')
        ->and($change->refresh()->status)->toBe(SubscriptionChangeStatus::Applied)
        ->and(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->studentCapacity())->toBe(200);
});

it('cancels a scheduled downgrade', function () {
    activeSubscription($this->school, 'professional');
    $change = inSchool($this->school, fn () => $this->service->scheduleDowngrade($this->manager, $this->school, planByCode('starter')));
    inSchool($this->school, fn () => $this->service->cancelChange($this->manager, $this->school, $change));

    expect($change->refresh()->status)->toBe(SubscriptionChangeStatus::Cancelled);

    $this->travelTo(now()->setDate(2027, 4, 26));
    app(SubscriptionProcessor::class)->run();
    $renewal = inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->school)->where('type', 'renewal')->first());
    expect($renewal->amount)->toBe('900.00');
});

it('does not apply a downgrade while active students exceed the target capacity, and never touches enrolments', function () {
    activeSubscription($this->school, 'standard');
    fakeActiveStudents(320);
    $change = inSchool($this->school, fn () => app(SubscriptionService::class)->scheduleDowngrade($this->manager, $this->school, planByCode('starter')));

    expect($change->blocked_reason)->not->toBeNull();

    $this->travelTo(now()->setDate(2027, 4, 26));
    app(SubscriptionProcessor::class)->run();
    $renewal = inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->school)->where('type', 'renewal')->where('status', 'pending')->first());

    expect($renewal->amount)->toBe('600.00')
        ->and($change->refresh()->status)->toBe(SubscriptionChangeStatus::Scheduled)
        ->and($this->manager->notifications()->where('data->event', 'downgrade_blocked')->count())->toBe(1);

    confirmPayment($renewal);
    $this->travelTo(now()->setDate(2027, 5, 1)->setTime(1, 0));
    app(SubscriptionProcessor::class)->run();

    expect(subscriptionOf($this->school)->plan_snapshot['code'])->toBe('standard');
});

it('refuses upgrades to lower plans, downgrades to higher plans and two open changes', function () {
    activeSubscription($this->school, 'standard');

    expect(fn () => inSchool($this->school, fn () => $this->service->requestUpgrade($this->manager, $this->school, planByCode('starter'))))->toThrow(ValidationException::class)
        ->and(fn () => inSchool($this->school, fn () => $this->service->scheduleDowngrade($this->manager, $this->school, planByCode('professional'))))->toThrow(ValidationException::class);

    inSchool($this->school, fn () => $this->service->scheduleDowngrade($this->manager, $this->school, planByCode('starter')));
    expect(fn () => inSchool($this->school, fn () => $this->service->requestUpgrade($this->manager, $this->school, planByCode('professional'))))->toThrow(ValidationException::class, 'Another plan change');
    expect(inPlatform(fn () => SubscriptionChange::query()->forSchool($this->school)->count()))->toBe(1);
});
