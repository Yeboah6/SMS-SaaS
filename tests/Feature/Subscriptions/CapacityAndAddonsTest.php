<?php

use App\Enums\SchoolRole;
use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\FulfilmentStatus;
use App\Enums\Subscriptions\SubscriptionAddonStatus;
use App\Exceptions\Subscriptions\CapacityExceededException;
use App\Models\Subscriptions\Addon;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use App\Services\Subscriptions\AddonCatalogueService;
use App\Services\Subscriptions\AddonPurchaseService;
use App\Services\Subscriptions\CapacityService;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\PlanCatalogueService;
use App\Services\Subscriptions\SmsWalletService;
use App\Services\Subscriptions\SubscriptionProcessor;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->plans = seedPlans();
    foreach (['starter' => '300.00', 'standard' => '600.00', 'professional' => '900.00'] as $code => $price) {
        pricePlan($code, $price);
    }
    $this->school = $this->fixture['bright'];
    $this->manager = schoolManager($this->school);
    $this->admin = subscriptionAdmin();
    $this->travelTo(now()->setDate(2027, 4, 1)->setTime(0, 0));
});

function makeAddon(string $code, AddonType $type, ?int $units, array $prices): Addon
{
    return inPlatform(function () use ($code, $type, $units, $prices) {
        $catalogue = app(AddonCatalogueService::class);
        $addon = $catalogue->create(subscriptionAdmin(), ['code' => $code, 'name' => ucfirst($code), 'type' => $type->value, 'unit_quantity' => $units]);
        $catalogue->setPrices(subscriptionAdmin(), $addon, $prices);
        $catalogue->setActive(subscriptionAdmin(), $addon, true);
        foreach (SubscriptionPlan::all() as $plan) {
            $plan->addons()->syncWithoutDetaching([$addon->id]);
        }

        return $addon->refresh();
    });
}

function buy($school, $manager, $addon, int $quantity)
{
    $purchase = inSchool($school, fn () => app(AddonPurchaseService::class)->request($manager, $school, $addon, $quantity));

    return [$purchase, inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($school)->findOrFail($purchase->billing_action_id))];
}

it('applies the base capacity of each plan', function (string $plan, ?int $capacity) {
    activeSubscription($this->school, $plan);

    expect(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->studentCapacity())->toBe($capacity);
})->with([['starter', 200], ['standard', 500], ['professional', 1000]]);

it('uses the negotiated Enterprise capacity set by the platform', function () {
    $service = app(SubscriptionService::class);

    expect(fn () => inPlatform(fn () => $service->startTrial($this->admin, $this->school, planByCode('enterprise'))))->toThrow(ValidationException::class, 'custom student capacity');

    inPlatform(fn () => $service->startTrial($this->admin, $this->school, planByCode('enterprise'), ['student_capacity' => 2500]));
    expect(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->studentCapacity())->toBe(2500);

    inPlatform(fn () => $service->updateTerms($this->admin, $this->school, ['student_capacity' => 3000]));
    expect(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->studentCapacity())->toBe(3000);
});

it('adds purchased blocks of 50 to the capacity only after payment', function () {
    activeSubscription($this->school);
    $addon = priceAddon('student-capacity-50', ['monthly' => '40.00']);

    [$purchase, $action] = buy($this->school, $this->manager, $addon, 3);

    expect($purchase->units)->toBe(150)
        ->and($action->amount)->toBe('120.00')
        ->and(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->studentCapacity())->toBe(200);

    confirmPayment($action);
    confirmPayment($action);

    $entitlements = inPlatform(fn () => app(EntitlementService::class)->for($this->school));
    expect($entitlements->studentCapacity())->toBe(350)
        ->and($entitlements->additionalStudentPlaces)->toBe(150);

    [, $second] = buy($this->school, $this->manager, $addon, 1);
    confirmPayment($second);
    expect(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->studentCapacity())->toBe(400);
});

it('always sells student capacity in blocks of 50', function () {
    $addon = inPlatform(fn () => app(AddonCatalogueService::class)->create($this->admin, ['code' => 'cap-odd', 'name' => 'Odd', 'type' => 'student_capacity', 'unit_quantity' => 37]));

    expect($addon->unit_quantity)->toBe(50)
        ->and(app(CapacityService::class)->additionalPlaces(3))->toBe(150);
});

it('prorates recurring add-ons and includes them in the renewal amount', function () {
    activeSubscription($this->school);
    $addon = priceAddon('student-capacity-50', ['monthly' => '40.00']);
    $this->travelTo(now()->setDate(2027, 4, 16)); // half of the period left

    [, $action] = buy($this->school, $this->manager, $addon, 2);
    expect($action->amount)->toBe('40.00');
    confirmPayment($action);

    $this->travelTo(now()->setDate(2027, 4, 26));
    app(SubscriptionProcessor::class)->run();
    $renewal = inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->school)->where('type', 'renewal')->where('status', 'pending')->first());

    expect($renewal->amount)->toBe('380.00');
});

it('checks capacity for enrolments and counts only active students, never staff', function () {
    activeSubscription($this->school);
    $capacity = app(CapacityService::class);

    // The count comes from real enrolments, so a school without students has none.
    expect($capacity->summary($this->school))->toMatchArray(['active' => 0, 'countAvailable' => true]);

    fakeActiveStudents(199);
    $capacity = app(CapacityService::class);
    expect($capacity->canEnrol($this->school))->toBeTrue()
        ->and($capacity->canEnrol($this->school, 2))->toBeFalse()
        ->and(fn () => $capacity->assertCanEnrol($this->school, 2))->toThrow(CapacityExceededException::class);

    // 30 staff members do not change anything.
    foreach (range(1, 30) as $i) {
        joinSchool(User::factory()->create(), $this->school, SchoolRole::Teacher);
    }
    expect(app(CapacityService::class)->summary($this->school)['active'])->toBe(199)
        ->and(app(CapacityService::class)->canEnrol($this->school))->toBeTrue();
});

it('sends capacity warnings once per capacity level', function () {
    activeSubscription($this->school);
    fakeActiveStudents(185);

    expect(app(CapacityService::class)->checkThresholds($this->school))->toBe('capacity_warning');
    app(CapacityService::class)->checkThresholds($this->school);

    fakeActiveStudents(200);
    expect(app(CapacityService::class)->checkThresholds($this->school))->toBe('capacity_reached')
        ->and($this->manager->notifications()->where('data->event', 'capacity_warning')->count())->toBe(1)
        ->and($this->manager->notifications()->where('data->event', 'capacity_reached')->count())->toBe(1);
});

it('refuses to remove capacity the active students depend on', function () {
    activeSubscription($this->school);
    [$purchase, $action] = buy($this->school, $this->manager, priceAddon('student-capacity-50', ['monthly' => '40.00']), 2);
    confirmPayment($action);
    fakeActiveStudents(260);

    expect(fn () => inPlatform(fn () => app(AddonPurchaseService::class)->remove($this->admin, $this->school, $purchase, 'Requested')))
        ->toThrow(ValidationException::class);

    fakeActiveStudents(180);
    inPlatform(fn () => app(AddonPurchaseService::class)->remove($this->admin, $this->school, $purchase, 'Requested'));
    expect(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->studentCapacity())->toBe(200);
});

it('credits SMS top-ups to the wallet once, after payment, separately from the included allowance', function () {
    activeSubscription($this->school);
    $sms = makeAddon('sms-1000', AddonType::SmsCredits, 1000, ['one_time' => '95.00']);

    [$purchase, $action] = buy($this->school, $this->manager, $sms, 2);
    expect($action->amount)->toBe('190.00')
        ->and(app(SmsWalletService::class)->balance($this->school))->toBe(0);

    confirmPayment($action);
    confirmPayment($action);

    $breakdown = inPlatform(fn () => app(SmsWalletService::class)->breakdown($this->school));
    expect($breakdown['purchased'])->toBe(2000)
        ->and($breakdown['included'])->toBe(0)
        ->and($breakdown['balance'])->toBe(2000)
        ->and($breakdown['ledgerTotal'])->toBe($breakdown['balance']);
});

it('activates storage and records training and onboarding for delivery', function () {
    activeSubscription($this->school);
    $storage = makeAddon('storage-5gb', AddonType::Storage, 5120, ['monthly' => '20.00']);
    // Phase 13.1: storage add-ons add to a configured plan storage allowance; on an unconfigured plan they are refused
    // (StorageQuotaTest). Plans are seeded without storage, so the platform sets it first.
    configurePlanStorage('starter', 1024);
    $training = makeAddon('training-day', AddonType::Training, null, ['one_time' => '500.00']);
    $onboarding = makeAddon('onboarding', AddonType::Onboarding, null, ['one_time' => '800.00']);

    [, $a1] = buy($this->school, $this->manager, $storage, 1);
    [$t, $a2] = buy($this->school, $this->manager, $training, 2);
    [$o, $a3] = buy($this->school, $this->manager, $onboarding, 1);
    collect([$a1, $a2, $a3])->each(fn ($a) => confirmPayment($a));

    expect(inPlatform(fn () => app(EntitlementService::class)->for($this->school))->storageQuotaMb())->toBe(1024 + 5120)
        ->and($t->refresh()->fulfilment_status)->toBe(FulfilmentStatus::Pending)
        ->and($t->status)->toBe(SubscriptionAddonStatus::Active)
        ->and($t->quantity)->toBe(2);

    inPlatform(fn () => app(AddonPurchaseService::class)->updateFulfilment($this->admin, $this->school, $o, FulfilmentStatus::Completed, 'Delivered on site'));
    expect($o->refresh()->fulfilment_status)->toBe(FulfilmentStatus::Completed);
});

it('refuses add-ons without a configured price, unavailable on the plan, or on a trial', function () {
    $addon = inPlatform(fn () => Addon::query()->where('code', 'student-capacity-50')->first());

    inSchool($this->school, fn () => app(SubscriptionService::class)->startTrial($this->manager, $this->school, planByCode('starter')));
    expect(fn () => buy($this->school, $this->manager, $addon, 1))->toThrow(ValidationException::class, 'active, paid subscription');

    activeSubscription($this->fixture['royal']);
    $royalManager = schoolManager($this->fixture['royal']);
    expect(fn () => buy($this->fixture['royal'], $royalManager, $addon, 1))->toThrow(ValidationException::class, 'No price');

    priceAddon('student-capacity-50', ['monthly' => '40.00']);
    inPlatform(fn () => app(PlanCatalogueService::class)->setAddons($this->admin, planByCode('starter'), []));
    expect(fn () => buy($this->fixture['royal'], $royalManager, $addon, 1))->toThrow(ValidationException::class, 'not available');
});
