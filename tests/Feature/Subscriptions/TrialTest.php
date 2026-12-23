<?php

use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\Feature;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Subscriptions\SchoolSubscription;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\SubscriptionProcessor;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    $this->school = $this->fixture['bright'];
    $this->manager = schoolManager($this->school);
    $this->service = app(SubscriptionService::class);
});

it('starts a 14-day trial of the selected plan without any payment', function () {
    $this->travelTo(now()->startOfMinute());
    $subscription = inSchool($this->school, fn () => $this->service->startTrial($this->manager, $this->school, planByCode('professional')));

    expect($subscription->status)->toBe(SubscriptionStatus::Trial)
        ->and($subscription->trial_started_at->equalTo(now()))->toBeTrue()
        ->and($subscription->trial_ends_at->equalTo(now()->addDays(14)))->toBeTrue()
        ->and($subscription->billing_frequency)->toBeNull()
        ->and(inPlatform(fn () => $subscription->billingActions()->count()))->toBe(0);
});

it('gives the trial the full feature set and capacity of the selected plan', function () {
    inSchool($this->school, fn () => $this->service->startTrial($this->manager, $this->school, planByCode('professional')));
    $entitlements = inPlatform(fn () => app(EntitlementService::class)->for($this->school));

    expect($entitlements->isTrial())->toBeTrue()
        ->and($entitlements->studentCapacity())->toBe(1000)
        ->and($entitlements->hasFeature(Feature::ApiAccess))->toBeTrue()
        ->and($entitlements->hasFeature(Feature::MultiCampus))->toBeFalse();
});

it('allows only one trial per school, whoever asks', function () {
    inSchool($this->school, fn () => $this->service->startTrial($this->manager, $this->school, planByCode('starter')));
    $otherManager = schoolManager($this->school);

    expect(fn () => inSchool($this->school, fn () => $this->service->startTrial($otherManager, $this->school, planByCode('standard'))))
        ->toThrow(ValidationException::class, 'already used its free trial')
        ->and(fn () => inPlatform(fn () => $this->service->startTrial(subscriptionAdmin(), $this->school, planByCode('standard'))))
        ->toThrow(ValidationException::class);

    // Even after the trial is cancelled, no second trial.
    inSchool($this->school, fn () => $this->service->cancel($this->manager, $this->school, 'Changed our mind'));
    expect(fn () => inSchool($this->school, fn () => $this->service->startTrial($this->manager, $this->school, planByCode('starter'))))->toThrow(ValidationException::class);
    expect(inPlatform(fn () => SchoolSubscription::query()->forSchool($this->school)->count()))->toBe(1);
});

it('refuses a trial to a school with a subscription history', function () {
    pricePlan('starter', '100.00');
    inPlatform(fn () => $this->service->subscribe(subscriptionAdmin(), $this->school, planByCode('starter'), BillingFrequency::Monthly));

    expect(fn () => inSchool($this->school, fn () => $this->service->startTrial($this->manager, $this->school, planByCode('starter'))))
        ->toThrow(ValidationException::class, 'without a subscription history');
});

it('does not let a school start a trial of the custom Enterprise plan', function () {
    expect(fn () => inSchool($this->school, fn () => $this->service->startTrial($this->manager, $this->school, planByCode('enterprise'))))
        ->toThrow(ValidationException::class);
});

it('enforces trial expiry on the server even before the scheduler runs', function () {
    inSchool($this->school, fn () => $this->service->startTrial($this->manager, $this->school, planByCode('starter')));
    $this->travel(15)->days();

    expect(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->grantsAccess)->toBeFalse()
        ->and(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::Trial);
});

it('expires trials and warns before they end, once', function () {
    inSchool($this->school, fn () => $this->service->startTrial($this->manager, $this->school, planByCode('starter')));
    $processor = app(SubscriptionProcessor::class);

    $this->travel(12)->days();
    expect($processor->run()['trial-reminders'])->toBe(1)
        ->and($processor->run()['trial-reminders'])->toBe(0);

    $this->travel(3)->days();
    expect($processor->run()['trials'])->toBe(1)
        ->and($processor->run()['trials'])->toBe(0)
        ->and(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::Expired)
        ->and(subscriptionOf($this->school)->expired_at)->not->toBeNull();

    expect($this->manager->notifications()->where('data->event', 'trial_expired')->count())->toBe(1)
        ->and($this->manager->notifications()->where('data->event', 'trial_ending')->count())->toBe(1);
});

it('keeps school account status and subscription status separate', function () {
    inSchool($this->school, fn () => $this->service->startTrial($this->manager, $this->school, planByCode('starter')));
    $this->travel(15)->days();
    app(SubscriptionProcessor::class)->run();

    expect($this->school->refresh()->status->value)->toBe('active')
        ->and(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::Expired);
});
