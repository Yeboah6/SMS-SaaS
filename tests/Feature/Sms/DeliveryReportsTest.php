<?php

use App\Enums\Sms\SmsDeliveryStatus;
use App\Enums\Sms\SmsEventStatus;
use App\Enums\Sms\SmsMessageStatus;
use App\Enums\Subscriptions\SmsTransactionType;
use App\Models\Sms\SmsDeliveryEvent;
use App\Models\Sms\SmsMessage;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Services\Sms\SmsProviderService;
use App\Services\Subscriptions\SmsWalletService;
use Illuminate\Support\Facades\Queue;

/*
| Phase 13: delivery tracking. Reports arrive by signed webhook (or by asking the provider) and are recorded once; only
| a correctly signed report for the provider's own message changes anything, and a final status is never overwritten.
| These are tests of the fake adapter's signed format. No real provider webhook has been received.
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
    smsCredits($this->bright, 10);
});

function sentSms($school, string $phone = '0241000001'): SmsMessage
{
    $message = queueSms($school, $phone);

    return inSchool($school, fn () => $message->refresh());
}

function smsEvents()
{
    return SmsDeliveryEvent::query()->orderBy('id')->get();
}

it('marks a text delivered from a signed report, once, also when the provider repeats the webhook', function () {
    $message = sentSms($this->bright);
    $body = smsReport([['id' => 'evt-1', 'message_id' => $message->provider_message_id, 'status' => 'delivered', 'occurred_at' => '2026-12-20T10:00:00Z']]);

    postSmsReport($this, $this->provider, $body, smsSignature($body))->assertOk();
    postSmsReport($this, $this->provider, $body, smsSignature($body))->assertOk();

    $message = inSchool($this->bright, fn () => $message->refresh());
    expect($message->delivery_status)->toBe(SmsDeliveryStatus::Delivered)
        ->and($message->delivered_at?->toIso8601ZuluString())->toBe('2026-12-20T10:00:00Z')
        ->and(smsEvents())->toHaveCount(1)
        ->and(smsEvents()->first()->status)->toBe(SmsEventStatus::Processed)
        ->and(smsEvents()->first()->school_id)->toBe($this->bright->id)
        ->and(smsEvents()->first()->signature_valid)->toBeTrue()
        // A delivery report never changes the charge.
        ->and(smsWallet($this->bright)['balance'])->toBe(9);
});

it('refuses unsigned, wrongly signed and switched-off reports, records them as rejected and changes nothing', function () {
    $message = sentSms($this->bright);
    $body = smsReport([['id' => 'evt-2', 'message_id' => $message->provider_message_id, 'status' => 'delivered']]);

    postSmsReport($this, $this->provider, $body)->assertStatus(401);
    postSmsReport($this, $this->provider, $body, smsSignature($body, 'a-different-secret-of-some-length'))->assertStatus(401);
    postSmsReport($this, $this->provider, $body.' ', smsSignature($body))->assertStatus(401); // body changed after signing

    expect(inSchool($this->bright, fn () => $message->refresh())->delivery_status)->toBe(SmsDeliveryStatus::Pending)
        ->and(smsEvents()->pluck('status')->unique()->all())->toBe([SmsEventStatus::Rejected])
        ->and(smsEvents()->every(fn ($e) => $e->signature_valid === false && $e->ip_address === '127.0.0.1' && $e->sms_message_id === null))->toBeTrue();

    // Reports switched off for the provider: even a correct signature is refused.
    inPlatform(fn () => app(SmsProviderService::class)->update(smsAdmin(), $this->provider, ['delivery_reports_enabled' => false]));
    postSmsReport($this, $this->provider, $body, smsSignature($body))->assertStatus(401);
    expect(inSchool($this->bright, fn () => $message->refresh())->delivery_status)->toBe(SmsDeliveryStatus::Pending);

    // Unknown provider, and a signed but unreadable body.
    $this->call('POST', SMS_WEBHOOK_HOST.'01jzzzzzzzzzzzzzzzzzzzzzzz', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertNotFound();
    inPlatform(fn () => app(SmsProviderService::class)->update(smsAdmin(), $this->provider, ['delivery_reports_enabled' => true]));
    postSmsReport($this, $this->provider, '{"nothing":true}', smsSignature('{"nothing":true}'))->assertStatus(400);
    expect(smsEvents()->last()->status)->toBe(SmsEventStatus::Rejected)->and(smsEvents()->last()->signature_valid)->toBeTrue();
});

it('matches reports only to the reporting provider\'s own messages', function () {
    $message = sentSms($this->bright);
    $other = inPlatform(fn () => app(SmsProviderService::class)->create(smsAdmin(), [
        'driver' => 'fake', 'name' => 'Second test SMS', 'sender_id' => 'OTHER', 'timeout_seconds' => 10, 'max_attempts' => 1,
        'retry_backoff_seconds' => 60, 'delivery_reports_enabled' => true,
        'credentials' => ['api_key' => TEST_SMS_API_KEY], 'webhook_secret' => 'second-provider-webhook-secret-0001',
    ]));

    // A correctly signed report from another provider naming this message's provider reference matches nothing.
    $body = smsReport([['id' => 'evt-3', 'message_id' => $message->provider_message_id, 'status' => 'undelivered']]);
    postSmsReport($this, $other, $body, smsSignature($body, 'second-provider-webhook-secret-0001'))->assertOk();

    expect(inSchool($this->bright, fn () => $message->refresh())->delivery_status)->toBe(SmsDeliveryStatus::Pending)
        ->and(smsEvents()->last()->status)->toBe(SmsEventStatus::Unmatched)
        ->and(smsEvents()->last()->school_id)->toBeNull()
        ->and(smsEvents()->last()->sms_message_id)->toBeNull();

    // An unknown reference from the right provider is recorded as unmatched too.
    $body = smsReport([['id' => 'evt-4', 'message_id' => 'FAKE-NOT-OURS', 'status' => 'delivered']]);
    postSmsReport($this, $this->provider, $body, smsSignature($body))->assertOk();
    expect(smsEvents()->last()->status)->toBe(SmsEventStatus::Unmatched);
});

it('keeps the charge of an undelivered text unless the policy returns it, and then returns it once', function () {
    $kept = sentSms($this->bright, '0241000001');
    $body = smsReport([['id' => 'evt-5', 'message_id' => $kept->provider_message_id, 'status' => 'undelivered', 'error' => 'Handset off']]);
    postSmsReport($this, $this->provider, $body, smsSignature($body))->assertOk();

    $kept = inSchool($this->bright, fn () => $kept->refresh());
    expect($kept->delivery_status)->toBe(SmsDeliveryStatus::Undelivered)
        ->and($kept->status)->toBe(SmsMessageStatus::Submitted)
        ->and($kept->failure_reason)->toBe('Handset off')
        ->and($kept->refunded_credits)->toBe(0)
        ->and(smsWallet($this->bright)['balance'])->toBe(9);

    smsPolicy(['refund_undelivered' => true]);
    $returned = sentSms($this->bright, '0241000002');
    $body = smsReport([
        ['id' => 'evt-6', 'message_id' => $returned->provider_message_id, 'status' => 'expired'],
        ['id' => 'evt-7', 'message_id' => $returned->provider_message_id, 'status' => 'failed'],
    ]);
    postSmsReport($this, $this->provider, $body, smsSignature($body))->assertOk();
    postSmsReport($this, $this->provider, $body, smsSignature($body))->assertOk();

    $returned = inSchool($this->bright, fn () => $returned->refresh());
    $refunds = inSchool($this->bright, fn () => SmsWalletTransaction::query()->where('type', SmsTransactionType::Refund->value)->get());

    expect($returned->delivery_status)->toBe(SmsDeliveryStatus::Expired)
        ->and($returned->refunded_credits)->toBe(1)
        ->and($refunds)->toHaveCount(1)
        ->and(smsWallet($this->bright)['balance'])->toBe(9)
        // The second report arrived after a final status: kept as history, ignored.
        ->and(smsEvents()->firstWhere('dedupe_key', 'provider:'.$this->provider->id.':evt-7')->status)->toBe(SmsEventStatus::Ignored);
});

it('never overwrites a final delivery status with a later report', function () {
    $message = sentSms($this->bright);
    $delivered = smsReport([['id' => 'evt-8', 'message_id' => $message->provider_message_id, 'status' => 'delivered']]);
    $late = smsReport([['id' => 'evt-9', 'message_id' => $message->provider_message_id, 'status' => 'pending']]);

    postSmsReport($this, $this->provider, $delivered, smsSignature($delivered))->assertOk();
    postSmsReport($this, $this->provider, $late, smsSignature($late))->assertOk();

    expect(inSchool($this->bright, fn () => $message->refresh())->delivery_status)->toBe(SmsDeliveryStatus::Delivered)
        ->and(smsEvents()->pluck('status')->all())->toBe([SmsEventStatus::Processed, SmsEventStatus::Ignored]);
});

it('re-queues lost jobs, closes interrupted sends with their credits returned, and checks reports on a schedule', function () {
    // A lost job: queued but never run.
    $queue = app('queue');
    Queue::fake();
    $lost = queueSms($this->bright, '0241000003');
    $interrupted = queueSms($this->bright, '0241000004');
    Queue::swap($queue);

    // A worker that stopped while waiting for the provider: charged and "sending".
    inSchool($this->bright, function () use ($interrupted) {
        app(SmsWalletService::class)->consume($this->bright, 1, ['reference' => 'sms:'.$interrupted->public_id, 'description' => 'SMS']);
        $interrupted->refresh()->forceFill(['status' => SmsMessageStatus::Sending, 'attempts' => 1, 'charged_credits' => 1])->save();
    });

    // An accepted text the provider will say is delivered when asked.
    $polled = sentSms($this->bright, '0241000005');
    smsOutbox()->statuses[$polled->provider_message_id] = SmsDeliveryStatus::Delivered;
    expect(smsWallet($this->bright)['balance'])->toBe(8);

    $this->travel(31)->minutes();
    $this->artisan('sms:process')->expectsOutput('requeued 1, interrupted 1, checked 1, unreported 0')->assertSuccessful();

    $fresh = fn (SmsMessage $m) => inSchool($this->bright, fn () => $m->refresh());
    expect($fresh($lost)->status)->toBe(SmsMessageStatus::Submitted)
        ->and($fresh($interrupted)->status)->toBe(SmsMessageStatus::Failed)
        ->and($fresh($interrupted)->refunded_credits)->toBe(1)
        ->and($fresh($polled)->delivery_status)->toBe(SmsDeliveryStatus::Delivered)
        // lost charged 1, interrupted returned, polled charged 1 earlier.
        ->and(smsWallet($this->bright)['balance'])->toBe(8);

    // Running again changes nothing.
    $this->artisan('sms:process')->assertSuccessful();
    expect(smsWallet($this->bright)['balance'])->toBe(8)
        ->and(inSchool($this->bright, fn () => SmsWalletTransaction::query()->where('type', SmsTransactionType::Refund->value)->count()))->toBe(1);

    // No report within the window: recorded as "not reported", never as delivered.
    $this->travel(73)->hours();
    $this->artisan('sms:process')->assertSuccessful();
    expect($fresh($lost)->delivery_status)->toBe(SmsDeliveryStatus::Unknown)
        ->and($fresh($polled)->delivery_status)->toBe(SmsDeliveryStatus::Delivered);
});
