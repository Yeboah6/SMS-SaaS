<?php

use App\Enums\AcademicStatus;
use App\Enums\Subscriptions\BillingFrequency;
use App\Models\Academic\AcademicTerm;
use App\Models\Subscriptions\SmsWallet;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionPeriod;
use App\Services\Subscriptions\PlanCatalogueService;
use App\Services\Subscriptions\SmsAllowanceService;
use App\Services\Subscriptions\SmsWalletService;
use App\Services\Subscriptions\SubscriptionProcessor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    pricePlan('starter', '300.00');
    inPlatform(fn () => app(PlanCatalogueService::class)->update(subscriptionAdmin(), planByCode('starter'), ['sms_allowance_per_term' => 500]));
    $this->school = $this->fixture['bright'];
    $this->term = $this->fixture['brightTerm'];
    // Phase 13.1: the running term's dates include the test dates (5 January to 6 April 2027). Under the default
    // "term_end" policy an allowance ends with its term, and the factory's dates (2025) are long past.
    inPlatform(fn () => $this->term->forceFill(['status' => AcademicStatus::Active, 'start_date' => '2027-01-04', 'end_date' => '2027-04-09'])->save());
    $this->travelTo(now()->setDate(2027, 1, 5)->setTime(9, 0));
});

it('allocates the termly allowance once per school and academic term', function () {
    activeSubscription($this->school);
    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();
    $this->artisan('subscriptions:allocate-sms')->assertSuccessful();

    expect(app(SmsWalletService::class)->balance($this->school))->toBe(500)
        ->and(inPlatform(fn () => app(SmsAllowanceService::class)->allocate($this->school, $this->term)))->toBe('already_allocated')
        ->and(inPlatform(fn () => SmsWalletTransaction::query()->forSchool($this->school)->where('type', 'allowance')->count()))->toBe(1);
});

it('refuses a duplicate allowance at the database level', function () {
    activeSubscription($this->school);
    app(SmsAllowanceService::class)->allocateDue();
    $wallet = inPlatform(fn () => SmsWallet::query()->forSchool($this->school)->first());

    expect(fn () => inPlatform(fn () => (new SmsWalletTransaction)->forceFill([
        'school_id' => $this->school->id, 'sms_wallet_id' => $wallet->id, 'type' => 'allowance', 'credits' => 500, 'balance_after' => 1000,
        'academic_term_id' => $this->term->id, 'created_at' => now(),
    ])->save()))->toThrow(UniqueConstraintViolationException::class);
});

it('does not allocate SMS on monthly renewals', function () {
    activeSubscription($this->school, 'starter', BillingFrequency::Monthly);
    app(SmsAllowanceService::class)->allocateDue();

    foreach ([2, 3, 4] as $month) {
        $this->travelTo(now()->setDate(2027, $month, 1));
        app(SubscriptionProcessor::class)->run();
        $renewal = inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->school)->where('type', 'renewal')->where('status', 'pending')->first());
        $renewal && confirmPayment($renewal);
        $this->travelTo(now()->setDate(2027, $month, 6));
        app(SubscriptionProcessor::class)->run();
        app(SmsAllowanceService::class)->allocateDue();
    }

    expect(inPlatform(fn () => SubscriptionPeriod::query()->forSchool($this->school)->count()))->toBe(4)
        ->and(app(SmsWalletService::class)->balance($this->school))->toBe(500);
});

it('allocates again for a new academic term', function () {
    activeSubscription($this->school);
    app(SmsAllowanceService::class)->allocateDue();

    inPlatform(function () {
        $this->term->forceFill(['status' => AcademicStatus::Closed])->save();
        AcademicTerm::factory()->for($this->fixture['brightYear'])->active()->create(['term_number' => 2, 'name' => 'Term 2', 'start_date' => '2027-04-26', 'end_date' => '2027-07-23']);
    });
    app(SmsAllowanceService::class)->allocateDue();

    // Both terms' allowances were given. Phase 13.1: under the default "term_end" policy the unused allowance of the
    // closed term expired first (before: carried over, balance 1000), so the balance is the new term's allowance.
    $breakdown = inPlatform(fn () => app(SmsWalletService::class)->breakdown($this->school));
    expect(app(SmsWalletService::class)->balance($this->school))->toBe(500)
        ->and($breakdown['included'])->toBe(1000)
        ->and($breakdown['expired'])->toBe(500)
        ->and($breakdown['ledgerTotal'])->toBe(500);
});

it('does not allocate when the plan allowance is unset or the subscription grants no access', function () {
    inPlatform(fn () => app(PlanCatalogueService::class)->update(subscriptionAdmin(), planByCode('standard'), ['sms_allowance_per_term' => null]));
    pricePlan('standard', '600.00');
    activeSubscription($this->fixture['royal'], 'standard');
    inPlatform(fn () => $this->fixture['royalTerm']->forceFill(['status' => AcademicStatus::Active])->save());

    expect(inPlatform(fn () => app(SmsAllowanceService::class)->allocate($this->fixture['royal'], $this->fixture['royalTerm'])))->toBe('not_configured')
        ->and(inPlatform(fn () => app(SmsAllowanceService::class)->allocate($this->school, $this->term)))->toBe('not_entitled');
});

it('keeps the wallet ledger consistent with the balance and refuses overdrafts', function () {
    activeSubscription($this->school);
    app(SmsAllowanceService::class)->allocateDue();
    $wallet = app(SmsWalletService::class);

    inPlatform(fn () => $wallet->consume($this->school, 120));
    expect(fn () => inPlatform(fn () => $wallet->consume($this->school, 1000)))->toThrow(ValidationException::class);

    $breakdown = inPlatform(fn () => $wallet->breakdown($this->school));
    expect($breakdown['balance'])->toBe(380)
        ->and($breakdown['consumed'])->toBe(120)
        ->and($breakdown['ledgerTotal'])->toBe(380)
        ->and(inPlatform(fn () => SmsWalletTransaction::query()->forSchool($this->school)->latest('id')->value('balance_after')))->toBe(380);
});
