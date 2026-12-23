<?php

use App\Enums\Payments\InvoiceStatus;
use App\Enums\Payments\PaymentAttemptStatus;
use App\Enums\Payments\PaymentStatus;
use App\Enums\Payments\WebhookEventStatus;
use App\Enums\SchoolRole;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Payments\PaymentAttempt;
use App\Models\Payments\PaymentWebhookEvent;
use App\Models\Payments\Receipt;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * Webhook handling with faked provider APIs. These tests prove signature checking, de-duplication and re-verification
 * logic; they are not evidence that real Paystack or Flutterwave deliveries work (that needs sandbox credentials and a
 * public URL).
 */

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    configurePaymentProviders();
    $this->bright = $this->fixture['bright'];
    $this->school = 'http://brightfuture.platform.test/school';
    $this->accountant = schoolManager($this->bright, SchoolRole::Accountant);

    $this->invoice = pendingSubscriptionInvoice($this->bright);
    providerApi([
        'api.paystack.co/transaction/initialize' => Http::response(paystackInitialized()),
        'api.flutterwave.com/v3/payments' => Http::response(['status' => 'success', 'data' => ['link' => 'https://checkout.flutterwave.com/v3/hosted/pay/fake']]),
    ]);
});

function startCheckout($test, string $provider = 'paystack'): PaymentAttempt
{
    $test->actingAs($test->accountant)->post("{$test->school}/billing/invoices/{$test->invoice->public_id}/pay", ['provider' => $provider])->assertRedirect();

    return lastAttempt($test->invoice);
}

function postWebhook($test, string $provider, string $body, array $headers)
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return $test->call('POST', "http://admin.platform.test/webhooks/payments/{$provider}", [], [], [], $server, $body);
}

it('applies a signed Paystack event only after re-verifying the transaction with the API', function () {
    $attempt = startCheckout($this);
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000))]);
    $body = paystackWebhook('charge.success', $attempt->reference, 30000);

    postWebhook($this, 'paystack', $body, ['Paystack-Signature' => paystackSignature($body)])->assertOk();

    Http::assertSent(fn (ClientRequest $r) => $r->url() === "https://api.paystack.co/transaction/verify/{$attempt->reference}");
    expect(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::Active)
        ->and($this->invoice->refresh()->status)->toBe(InvoiceStatus::Paid)
        ->and(inPlatform(fn () => PaymentWebhookEvent::query()->sole()->status))->toBe(WebhookEventStatus::Processed);
});

it('acknowledges duplicate deliveries without applying them twice', function () {
    $attempt = startCheckout($this);
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000))]);
    $body = paystackWebhook('charge.success', $attempt->reference, 30000);

    postWebhook($this, 'paystack', $body, ['Paystack-Signature' => paystackSignature($body)])->assertOk();
    $periodEnd = subscriptionOf($this->bright)->current_period_end;
    postWebhook($this, 'paystack', $body, ['Paystack-Signature' => paystackSignature($body)])->assertOk();

    // The customer also comes back from checkout: the return page verifies again, still nothing is applied twice.
    $this->actingAs($this->accountant)->get("{$this->school}/billing/payments/".paymentOf($this->invoice)->public_id.'/return')->assertOk();

    expect(inPlatform(fn () => PaymentWebhookEvent::query()->count()))->toBe(1)
        ->and(inPlatform(fn () => Receipt::query()->count()))->toBe(1)
        ->and(subscriptionOf($this->bright)->current_period_end->equalTo($periodEnd))->toBeTrue()
        ->and(inPlatform(fn () => DB::table('subscription_periods')->where('school_id', $this->bright->id)->count()))->toBe(1);
});

it('rejects events with an invalid, missing or expired signature and never processes them', function () {
    $attempt = startCheckout($this);
    $body = paystackWebhook('charge.success', $attempt->reference, 30000);

    postWebhook($this, 'paystack', $body, ['Paystack-Signature' => paystackSignature($body, secret: 'whsec_wrong')])->assertUnauthorized();
    postWebhook($this, 'paystack', $body, [])->assertUnauthorized();
    postWebhook($this, 'paystack', $body, ['Paystack-Signature' => paystackSignature($body, time() - 3600)])->assertUnauthorized();
    // A valid signature for a different body (tampered amount).
    postWebhook($this, 'paystack', paystackWebhook('charge.success', $attempt->reference, 1), ['Paystack-Signature' => paystackSignature($body)])->assertUnauthorized();
    // The legacy header is refused unless explicitly enabled.
    postWebhook($this, 'paystack', $body, ['X-Paystack-Signature' => hash_hmac('sha512', $body, TEST_PAYSTACK_SECRET)])->assertUnauthorized();

    Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), '/transaction/verify/'));
    expect(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::PendingPayment)
        ->and(inPlatform(fn () => PaymentWebhookEvent::query()->where('signature_valid', true)->count()))->toBe(0)
        ->and(inPlatform(fn () => PaymentWebhookEvent::query()->pluck('status')->unique()->map->value->all()))->toBe(['rejected']);
});

it('accepts the legacy Paystack signature only when it is enabled', function () {
    config(['payments.providers.paystack.legacy_signature' => true, 'payments.providers.paystack.webhook_secret' => null]);
    app()->forgetScopedInstances();
    $attempt = startCheckout($this);
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000))]);
    $body = paystackWebhook('charge.success', $attempt->reference, 30000);

    postWebhook($this, 'paystack', $body, ['X-Paystack-Signature' => hash_hmac('sha512', $body, TEST_PAYSTACK_SECRET)])->assertOk();

    expect(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::Active);
});

it('answers 400 to a signed but malformed event and 404 to an unknown provider', function () {
    $body = '{"not":"an event"}';

    postWebhook($this, 'paystack', $body, ['Paystack-Signature' => paystackSignature($body)])->assertStatus(400);
    postWebhook($this, 'stripe', $body, [])->assertNotFound();
});

it('does not trust the event body: a forged success is checked against the API', function () {
    $attempt = startCheckout($this);
    // The (validly signed) event says success, but the provider's API says the charge failed.
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000, 'failed'))]);
    $body = paystackWebhook('charge.success', $attempt->reference, 30000);

    postWebhook($this, 'paystack', $body, ['Paystack-Signature' => paystackSignature($body)])->assertOk();

    expect(lastAttempt($this->invoice)->status)->toBe(PaymentAttemptStatus::Failed)
        ->and(paymentOf($this->invoice)->status)->toBe(PaymentStatus::Failed)
        ->and(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::PendingPayment);
});

it('never downgrades a confirmed payment because of a late or out-of-order event', function () {
    $attempt = startCheckout($this);
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000))]);
    $success = paystackWebhook('charge.success', $attempt->reference, 30000);
    postWebhook($this, 'paystack', $success, ['Paystack-Signature' => paystackSignature($success)])->assertOk();

    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000, 'failed'))]);
    $failed = paystackWebhook('charge.failed', $attempt->reference, 30000, 'failed');
    postWebhook($this, 'paystack', $failed, ['Paystack-Signature' => paystackSignature($failed)])->assertOk();

    expect(paymentOf($this->invoice)->status)->toBe(PaymentStatus::Successful)
        ->and(lastAttempt($this->invoice)->status)->toBe(PaymentAttemptStatus::Successful)
        ->and(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::Active);
});

it('records events for unknown references as unmatched', function () {
    $body = paystackWebhook('charge.success', 'PAY-UNKNOWN-1', 30000);

    postWebhook($this, 'paystack', $body, ['Paystack-Signature' => paystackSignature($body)])->assertOk();

    expect(inPlatform(fn () => PaymentWebhookEvent::query()->sole()->status))->toBe(WebhookEventStatus::Unmatched);
    Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), '/transaction/verify/'));
});

it('handles Flutterwave webhooks with the verif-hash header and verifies by transaction id', function () {
    $attempt = startCheckout($this, 'flutterwave');
    providerApi(['api.flutterwave.com/v3/transactions/288200108/verify' => Http::response(flutterwaveTransaction($attempt->reference, '300.00'))]);
    $body = json_encode(['event' => 'charge.completed', 'data' => ['id' => 288200108, 'tx_ref' => $attempt->reference, 'amount' => 300, 'currency' => 'GHS', 'status' => 'successful']]);

    postWebhook($this, 'flutterwave', $body, ['verif-hash' => 'wrong-hash'])->assertUnauthorized();
    expect(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::PendingPayment);

    postWebhook($this, 'flutterwave', $body, ['verif-hash' => TEST_FLUTTERWAVE_HASH])->assertOk();

    Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://api.flutterwave.com/v3/transactions/288200108/verify');
    expect(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::Active)
        ->and(paymentOf($this->invoice)->provider_transaction_id)->toBe('288200108');
});

it('rejects a Flutterwave transaction id that belongs to another reference', function () {
    $attempt = startCheckout($this, 'flutterwave');
    providerApi(['api.flutterwave.com/v3/transactions/999/verify' => Http::response(flutterwaveTransaction('SOMEONE-ELSE-1', '300.00', id: 999))]);
    $body = json_encode(['event' => 'charge.completed', 'data' => ['id' => 999, 'tx_ref' => $attempt->reference, 'amount' => 300, 'currency' => 'GHS', 'status' => 'successful']]);

    postWebhook($this, 'flutterwave', $body, ['verif-hash' => TEST_FLUTTERWAVE_HASH])->assertOk();

    expect(paymentOf($this->invoice)->review_status)->toBe('review')
        ->and(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::PendingPayment);
});

it('stores no secrets, signatures or raw payloads in webhook records', function () {
    $attempt = startCheckout($this);
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000))]);
    $body = paystackWebhook('charge.success', $attempt->reference, 30000);
    $signature = paystackSignature($body);
    postWebhook($this, 'paystack', $body, ['Paystack-Signature' => $signature])->assertOk();
    postWebhook($this, 'paystack', $body, ['Paystack-Signature' => 't=1,v1=bad'])->assertUnauthorized();

    $stored = json_encode(inPlatform(fn () => DB::table('payment_webhook_events')->get()))
        .json_encode(DB::table('platform_audit_logs')->get())
        .json_encode(DB::table('school_audit_logs')->get())
        .json_encode(DB::table('payments')->get())
        .json_encode(DB::table('payment_attempts')->get());

    foreach ([TEST_PAYSTACK_SECRET, TEST_PAYSTACK_WEBHOOK_SECRET, TEST_FLUTTERWAVE_SECRET, TEST_FLUTTERWAVE_HASH, explode(':', $signature)[1]] as $secret) {
        expect($stored)->not->toContain($secret);
    }
});

it('refuses webhooks for a provider that is not configured', function () {
    configurePaymentProviders(true, false);
    $body = json_encode(['event' => 'charge.completed', 'data' => ['id' => 1]]);

    postWebhook($this, 'flutterwave', $body, ['verif-hash' => TEST_FLUTTERWAVE_HASH])->assertStatus(503);
    expect(inPlatform(fn () => PaymentWebhookEvent::query()->count()))->toBe(0);
});
