<?php

use App\Enums\Sms\SmsDeliveryStatus;
use App\Enums\Sms\SmsMessageStatus;
use App\Enums\Subscriptions\SmsTransactionType;
use App\Jobs\Sms\SendSmsMessage;
use App\Models\Sms\SmsMessage;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Services\Sms\SmsSender;
use App\Services\Sms\SmsUnavailable;
use App\Services\Subscriptions\SmsWalletService;
use App\Services\Subscriptions\SubscriptionService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/*
| Phase 13: sending and charging. A text is charged once when it is handed to the provider (segments x credits per
| segment, included credits first); refused or unreachable texts are "failed" and their credits returned once; without
| enough credits a text is "skipped" and nothing is charged. "Submitted" means accepted by the provider, not delivered.
| Only the fake adapter is used: no real SMS is sent.
*/

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    seedPlans();
    pricePlan('starter', '300.00');
    activeSubscription($this->bright);
    activeSubscription($this->royal);
    $this->provider = smsProvider();
});

function ledgerOf($school)
{
    return inSchool($school, fn () => SmsWalletTransaction::query()->orderBy('id')->get());
}

it('charges a text once when the provider accepts it, and records it as accepted, not delivered', function () {
    smsCredits($this->bright, 10);

    $message = queueSms($this->bright, '024 100 0001', 'Sports day is on Friday.');
    $message = inSchool($this->bright, fn () => $message->refresh());

    expect($message->status)->toBe(SmsMessageStatus::Submitted)
        ->and($message->delivery_status)->toBe(SmsDeliveryStatus::Pending)
        ->and($message->delivered_at)->toBeNull()
        ->and($message->provider_message_id)->toStartWith('FAKE-')
        ->and($message->charged_credits)->toBe(1)->and($message->attempts)->toBe(1)
        ->and(smsOutbox()->sent)->toHaveCount(1)
        ->and(smsOutbox()->sent[0]->to)->toBe('+233241000001')
        ->and(smsOutbox()->sent[0]->senderId)->toBe('SCHOOL')
        ->and(smsWallet($this->bright)['balance'])->toBe(9);

    $charge = ledgerOf($this->bright)->last();
    expect($charge->type)->toBe(SmsTransactionType::Consumption)->and($charge->credits)->toBe(-1)
        ->and($charge->reference)->toBe('sms:'.$message->public_id);

    // Running the job again (a retried or duplicated job) neither sends nor charges again.
    inSchool($this->bright, fn () => app(SmsSender::class)->send($message->id));
    expect(smsOutbox()->sent)->toHaveCount(1)->and(smsWallet($this->bright)['balance'])->toBe(9);
});

it('charges by segment and uses included credits before purchased ones', function () {
    smsIncluded($this->bright, 3);
    smsCredits($this->bright, 10);

    $message = queueSms($this->bright, '0241000001', str_repeat('Long notice. ', 20)); // 260 GSM characters: 2 segments
    $wallet = smsWallet($this->bright);

    expect(inSchool($this->bright, fn () => $message->refresh())->segments)->toBe(2)
        ->and($wallet['includedRemaining'])->toBe(1)->and($wallet['purchasedRemaining'])->toBe(10)->and($wallet['balance'])->toBe(11);

    queueSms($this->bright, '0241000002', str_repeat('Long notice. ', 20));
    $wallet = smsWallet($this->bright);
    expect($wallet['includedRemaining'])->toBe(0)->and($wallet['purchasedRemaining'])->toBe(9);
});

it('returns the credits of a text the provider refused, once, and records the reason', function () {
    smsCredits($this->bright, 5);
    rejectNext('Number barred');

    $message = inSchool($this->bright, fn () => queueSms($this->bright, '0241000001')->refresh());

    expect($message->status)->toBe(SmsMessageStatus::Failed)
        ->and($message->failure_reason)->toBe('Number barred')
        ->and($message->charged_credits)->toBe(1)->and($message->refunded_credits)->toBe(1)
        ->and(smsWallet($this->bright)['balance'])->toBe(5)
        ->and(ledgerOf($this->bright)->pluck('type')->map->value->all())->toBe(['top_up', 'consumption', 'refund']);

    // Finishing it again does not return the credits twice.
    inSchool($this->bright, fn () => app(SmsSender::class)->finish($message, SmsMessageStatus::Failed, 'Again'));
    expect(smsWallet($this->bright)['balance'])->toBe(5)->and(smsWallet($this->bright)['returned'])->toBe(1);
});

it('retries an unreachable provider up to its attempts, charging once and returning the credits when it gives up', function () {
    smsCredits($this->bright, 5);
    unreachable();

    $message = inSchool($this->bright, fn () => queueSms($this->bright, '0241000001')->refresh());

    expect($message->status)->toBe(SmsMessageStatus::Failed)
        ->and($message->attempts)->toBe(3)
        ->and(smsOutbox()->sent)->toBe([])
        ->and(ledgerOf($this->bright)->where('type', SmsTransactionType::Consumption)->count())->toBe(1)
        ->and(ledgerOf($this->bright)->where('type', SmsTransactionType::Refund)->count())->toBe(1)
        ->and(smsWallet($this->bright)['balance'])->toBe(5);
});

it('skips a text without enough credits: nothing is sent or charged and the balance never goes below zero', function () {
    $message = inSchool($this->bright, fn () => queueSms($this->bright, '0241000001')->refresh());

    expect($message->status)->toBe(SmsMessageStatus::Skipped)
        ->and($message->failure_reason)->toBe('Not enough SMS credits.')
        ->and($message->charged_credits)->toBe(0)
        ->and(smsOutbox()->sent)->toBe([])
        ->and(ledgerOf($this->bright))->toHaveCount(0)
        ->and(fn () => inPlatform(fn () => app(SmsWalletService::class)->consume($this->bright, 1)))->toThrow(ValidationException::class);
});

it('lets competing sends take the last credit only once (wallet row lock), never going negative', function () {
    smsCredits($this->bright, 1);

    // Two texts queued before either is sent (as concurrent requests would), then both jobs run.
    Queue::fake();
    $first = queueSms($this->bright, '0241000001');
    $second = queueSms($this->bright, '0241000002');
    inSchool($this->bright, function () use ($first, $second) {
        app(SmsSender::class)->send($first->id);
        app(SmsSender::class)->send($second->id);
    });

    $statuses = smsMessages($this->bright)->pluck('status')->map->value->all();
    expect($statuses)->toBe(['submitted', 'skipped'])
        ->and(smsWallet($this->bright)['balance'])->toBe(0)
        ->and(inPlatform(fn () => app(SmsWalletService::class)->check($this->bright))['consistent'])->toBeTrue();
});

it('queues the same message for the same number only once', function () {
    smsCredits($this->bright, 5);

    expect(queueSms($this->bright, '0241000001', 'Fees due', 'fees:invoice-1'))->not->toBeNull()
        ->and(queueSms($this->bright, '+233241000001', 'Fees due', 'fees:invoice-1'))->toBeNull()
        ->and(queueSms($this->bright, '0241000002', 'Fees due', 'fees:invoice-1'))->not->toBeNull()
        ->and(smsMessages($this->bright))->toHaveCount(2)
        ->and(smsWallet($this->bright)['balance'])->toBe(3);
});

it('refuses texts to unusable numbers and while the subscription does not grant access', function () {
    smsCredits($this->bright, 5);

    expect(fn () => queueSms($this->bright, 'not a number'))->toThrow(SmsUnavailable::class, 'No usable mobile number');

    inPlatform(fn () => app(SubscriptionService::class)->suspend(subscriptionAdmin(), $this->bright, 'Unpaid'));
    expect(fn () => queueSms($this->bright, '0241000001'))->toThrow(SmsUnavailable::class, 'subscription is not active')
        ->and(smsMessages($this->bright))->toHaveCount(0)
        // Credits already in the wallet are kept while the school cannot send (documented policy).
        ->and(smsWallet($this->bright)['balance'])->toBe(5);
});

it('sends inside the school that queued the text, also when the worker starts without a school', function () {
    smsCredits($this->bright, 5);
    smsCredits($this->royal, 5);
    $queue = app('queue');
    Queue::fake();
    $message = queueSms($this->bright, '0241000001');
    Queue::assertPushed(SendSmsMessage::class, fn (SendSmsMessage $job) => $job->schoolId === $this->bright->id && $job->messageId === $message->id);
    Queue::swap($queue);

    // The worker runs the serialised job through its middleware (RestoreSchoolContext) with no school of its own.
    $job = inSchool($this->bright, fn () => new SendSmsMessage($message->id));
    app(SchoolContext::class)->clear();
    dispatch_sync($job);

    expect(inSchool($this->bright, fn () => SmsMessage::query()->find($message->id)->status))->toBe(SmsMessageStatus::Submitted)
        ->and(smsWallet($this->bright)['balance'])->toBe(4)
        ->and(smsWallet($this->royal)['balance'])->toBe(5)
        // A message of one school can never be sent from another school's context.
        ->and(inSchool($this->royal, fn () => SmsMessage::query()->find($message->id)))->toBeNull();
});
