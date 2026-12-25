<?php

use App\Enums\Finance\FeeCheckoutStatus;
use App\Enums\Finance\FeeInvoiceStatus;
use App\Enums\Finance\FeePaymentSource;
use App\Enums\Finance\FeeRefundStatus;
use App\Enums\Payments\WebhookEventStatus;
use App\Models\Finance\FeeCheckout;
use App\Models\Finance\FeePayment;
use App\Models\Finance\FeeRefund;
use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentWebhookEvent;
use App\Models\Payments\Refund;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Services\Finance\FeePaymentService;
use App\Services\Finance\FinanceSettings;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Online school-fee payments through the Phase 7 provider adapters, with every provider call faked. These tests prove
| the server-side verification, idempotency and separation from SaaS billing; they are not evidence that real Paystack
| or Flutterwave deliveries work (that needs sandbox credentials, a linked subaccount and a public URL).
*/

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    $this->ama = $this->f['ama'];
    configurePaymentProviders();
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->f['brightTerms'][2]);
    $this->invoice = invoiceOf($this->bright, $this->ama);
    providerApi(['api.paystack.co/transaction/initialize' => Http::response(paystackInitialized('https://checkout.paystack.com/fee-access'))]);
});

function linkSettlement($test, string $code = 'ACCT_brightfuture01'): void
{
    app(FinanceSettings::class)->setSubaccount($test->bright, 'paystack', $code);
}

function startFeeCheckout($test, string $amount = '500.00'): FeeCheckout
{
    $test->actingAs($test->owner)->post(BRIGHT_SCHOOL.'/finance/online-payments', [
        'student_id' => $test->ama->public_id, 'provider' => 'paystack', 'email' => 'parent@example.test',
        'allocations' => [['invoice_id' => $test->invoice->public_id, 'amount' => $amount]],
    ])->assertSessionHasNoErrors()->assertRedirect();

    return inSchool($test->bright, fn () => FeeCheckout::query()->latest('id')->firstOrFail());
}

function feeWebhook($test, FeeCheckout $checkout, int $minor)
{
    $body = paystackWebhook('charge.success', $checkout->reference, $minor);
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_PAYSTACK_SIGNATURE' => paystackSignature($body)];

    return $test->call('POST', 'http://admin.platform.test/webhooks/payments/paystack', [], [], [], $server, $body);
}

it('offers online payment only when the school has its own settlement account linked', function () {
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/finance/online-payments/create')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/finance/online-payments/create')->where('providers', []));
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/online-payments', [
        'student_id' => $this->ama->public_id, 'provider' => 'paystack', 'email' => 'parent@example.test',
        'allocations' => [['invoice_id' => $this->invoice->public_id, 'amount' => '500.00']],
    ])->assertSessionHasErrors('provider');

    Artisan::call('school-fees:settlement', ['school' => 'brightfuture', 'provider' => 'paystack', 'code' => 'ACCT_brightfuture01']);

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/finance/online-payments/create')
        ->assertInertia(fn (Assert $page) => $page->where('providers.0.value', 'paystack'));
    expect(inSchool($this->bright, fn () => app(FinanceSettings::class)->subaccount('paystack')))->toBe('ACCT_brightfuture01')
        ->and(inSchool($this->f['royal'], fn () => app(FinanceSettings::class)->subaccount('paystack')))->toBeNull();
});

it('starts a provider-hosted checkout that settles to the school and refuses more than is owed', function () {
    linkSettlement($this);

    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/online-payments', [
        'student_id' => $this->ama->public_id, 'provider' => 'paystack', 'email' => 'parent@example.test',
        'allocations' => [['invoice_id' => $this->invoice->public_id, 'amount' => '500.01']],
    ])->assertSessionHasErrors('allocations.0.amount');

    $checkout = startFeeCheckout($this, '200.00');

    Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'transaction/initialize')
        && $r['subaccount'] === 'ACCT_brightfuture01' && $r['reference'] === $checkout->reference && $r['amount'] === '20000'
        && ! isset($r['card']) && $r['metadata']['purpose'] === 'school_fee');
    expect($checkout->status)->toBe(FeeCheckoutStatus::Pending)
        ->and($checkout->reference)->toStartWith('FEE-')
        ->and($checkout->checkout_url)->toBe('https://checkout.paystack.com/fee-access')
        ->and(inSchool($this->bright, fn () => FeePayment::query()->count()))->toBe(0);
});

it('records the payment once, after server-side verification, however many times it is reported', function () {
    linkSettlement($this);
    $checkout = startFeeCheckout($this);
    $period = subscriptionOf($this->bright)->current_period_end;
    $wallet = inPlatform(fn () => SmsWalletTransaction::query()->count());
    $platformPayments = inPlatform(fn () => Payment::query()->count());
    $platformInvoices = inPlatform(fn () => Invoice::query()->count());
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($checkout->reference, 50000, metadata: ['checkout' => $checkout->public_id]))]);

    feeWebhook($this, $checkout, 50000)->assertOk();
    feeWebhook($this, $checkout, 50000)->assertOk();
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/online-payments/{$checkout->public_id}/return")->assertRedirect();
    $this->travel(31)->minutes();
    Artisan::call('school-fees:process');

    $payment = inSchool($this->bright, fn () => FeePayment::query()->sole());
    Http::assertSent(fn (ClientRequest $r) => $r->url() === "https://api.paystack.co/transaction/verify/{$checkout->reference}");

    expect($payment->source)->toBe(FeePaymentSource::Online)
        ->and((string) $payment->amount)->toBe('500.00')
        ->and($checkout->refresh()->status)->toBe(FeeCheckoutStatus::Successful)
        ->and($checkout->fee_payment_id)->toBe($payment->id)
        ->and($this->invoice->refresh()->status)->toBe(FeeInvoiceStatus::Paid)
        ->and(inPlatform(fn () => PaymentWebhookEvent::query()->count()))->toBe(1)
        ->and(inPlatform(fn () => PaymentWebhookEvent::query()->sole()->status))->toBe(WebhookEventStatus::Processed);

    // School fees never touch the platform's SaaS billing: no platform payment or invoice, the subscription period
    // and the SMS wallet are unchanged.
    expect(inPlatform(fn () => Payment::query()->count()))->toBe($platformPayments)
        ->and(inPlatform(fn () => Invoice::query()->count()))->toBe($platformInvoices)
        ->and(subscriptionOf($this->bright)->current_period_end->toIso8601String())->toBe($period->toIso8601String())
        ->and(inPlatform(fn () => SmsWalletTransaction::query()->count()))->toBe($wallet);
});

it('never trusts the browser: returning from checkout records nothing until the provider confirms', function () {
    linkSettlement($this);
    $checkout = startFeeCheckout($this);
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($checkout->reference, 50000, 'pending'))]);

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/online-payments/{$checkout->public_id}/return?status=success&reference={$checkout->reference}")->assertRedirect();
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/online-payments/{$checkout->public_id}/refresh")->assertSessionHas('error');

    expect($checkout->refresh()->status)->toBe(FeeCheckoutStatus::Pending)
        ->and(inSchool($this->bright, fn () => FeePayment::query()->count()))->toBe(0);
});

it('holds a mismatched provider transaction for review instead of recording it', function () {
    linkSettlement($this);
    $checkout = startFeeCheckout($this);
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($checkout->reference, 100))]);

    feeWebhook($this, $checkout, 100)->assertOk();

    expect($checkout->refresh()->status)->toBe(FeeCheckoutStatus::Review)
        ->and($checkout->failure_reason)->toBe('The amount or currency paid does not match the checkout.')
        ->and(inSchool($this->bright, fn () => FeePayment::query()->count()))->toBe(0);
});

it('lets staff refund a verified online payment but not reverse it', function () {
    linkSettlement($this);
    $checkout = startFeeCheckout($this);
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($checkout->reference, 50000))]);
    feeWebhook($this, $checkout, 50000)->assertOk();
    $payment = inSchool($this->bright, fn () => FeePayment::query()->sole());

    expect(fn () => inSchool($this->bright, fn () => app(FeePaymentService::class)->reverse($this->owner, $payment, 'Customer disputed')))
        ->toThrow(ValidationException::class, 'Record a refund instead.');
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/payments/{$payment->public_id}")->assertInertia(fn (Assert $page) => $page->where('can.reverse', false)->where('can.refund', true));

    // A checkout of another school's provider reference is never found from this school.
    $this->actingAs($this->f['royalOwner'])->get(ROYAL_SCHOOL."/finance/online-payments/{$checkout->public_id}")->assertNotFound();
});

// Phase 11.1: a refund of a verified online payment through the provider is only recorded, never sent to the provider,
// and counts once someone confirms it with the provider's refund reference. No SaaS refund, payment or subscription
// record is touched along the way.
it('records a provider refund of a verified online payment and completes it only when confirmed', function () {
    linkSettlement($this);
    $checkout = startFeeCheckout($this);
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($checkout->reference, 50000))]);
    feeWebhook($this, $checkout, 50000)->assertOk();
    $payment = inSchool($this->bright, fn () => FeePayment::query()->sole());
    $saas = fn () => inPlatform(fn () => [
        Payment::query()->count(), Invoice::query()->count(), Refund::query()->count(), SmsWalletTransaction::query()->count(), SchoolSubscription::query()->max('updated_at'),
    ]);
    $before = $saas();

    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/payments/{$payment->public_id}/refunds", ['amount' => '100.00', 'channel' => 'provider', 'reason' => 'Paid for the wrong child'])
        ->assertSessionHasNoErrors();
    $refund = inSchool($this->bright, fn () => FeeRefund::query()->sole());

    expect($refund->status)->toBe(FeeRefundStatus::AwaitingProvider)
        ->and((string) $this->invoice->refresh()->amount_paid)->toBe('500.00');
    // Nothing was sent to the provider for the refund.
    Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), 'refund'));

    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/payments/{$payment->public_id}/refunds/{$refund->public_id}/confirm", [
        'external_reference' => '3018284', 'completed_on' => '2027-01-15',
    ])->assertSessionHasNoErrors();

    expect($refund->refresh()->status)->toBe(FeeRefundStatus::Completed)
        ->and($refund->external_reference)->toBe('3018284')
        ->and((string) $payment->refresh()->refunded_amount)->toBe('100.00')
        ->and((string) $this->invoice->refresh()->amount_paid)->toBe('400.00')
        ->and($this->invoice->status)->toBe(FeeInvoiceStatus::PartiallyPaid)
        ->and($saas())->toBe($before);
});
