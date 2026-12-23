<?php

use App\Enums\Subscriptions\BillingFrequency;
use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentAttempt;
use App\Models\Platform\School;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\User;
use App\Services\Payments\PaymentService;
use App\Services\Payments\PaymentVerificationService;
use App\Services\Subscriptions\SubscriptionService;
use App\Support\Money;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * Payment test helpers. Every provider call is faked with Http::fake: these tests never reach Paystack or Flutterwave.
 * The keys below are obviously fake placeholders in the providers' test-key format, not real credentials.
 */

const TEST_PAYSTACK_SECRET = 'sk_test_fake_key_for_automated_tests';
const TEST_PAYSTACK_WEBHOOK_SECRET = 'whsec_fake_signing_secret_for_tests';
const TEST_FLUTTERWAVE_SECRET = 'FLWSECK_TEST-fake-key-for-automated-tests-X';
const TEST_FLUTTERWAVE_HASH = 'fake-flutterwave-secret-hash';

function configurePaymentProviders(bool $paystack = true, bool $flutterwave = true): void
{
    config([
        'payments.providers.paystack.enabled' => $paystack,
        'payments.providers.paystack.mode' => 'test',
        'payments.providers.paystack.secret_key' => $paystack ? TEST_PAYSTACK_SECRET : null,
        'payments.providers.paystack.public_key' => $paystack ? 'pk_test_fake' : null,
        'payments.providers.paystack.webhook_secret' => $paystack ? TEST_PAYSTACK_WEBHOOK_SECRET : null,
        'payments.providers.paystack.legacy_signature' => false,
        'payments.providers.flutterwave.enabled' => $flutterwave,
        'payments.providers.flutterwave.mode' => 'test',
        'payments.providers.flutterwave.secret_key' => $flutterwave ? TEST_FLUTTERWAVE_SECRET : null,
        'payments.providers.flutterwave.public_key' => $flutterwave ? 'FLWPUBK_TEST-fake' : null,
        'payments.providers.flutterwave.secret_hash' => $flutterwave ? TEST_FLUTTERWAVE_HASH : null,
        'payments.default_provider' => 'paystack',
        'payments.allow_provider_choice' => true,
    ]);
    app()->forgetScopedInstances();
}

/**
 * Fakes the provider APIs. Unlike repeated Http::fake() calls (where the first matching stub keeps winning), each call
 * replaces the routes, so a test can change what the provider answers. Patterns are URL globs without the scheme;
 * a value may be a response or a closure receiving the request. Unmatched requests get a 418 so they stand out.
 */
function providerApi(array $routes): void
{
    app()->instance('tests.provider_routes', $routes);

    if (app()->bound('tests.provider_faked')) {
        return;
    }

    app()->instance('tests.provider_faked', true);
    Http::fake(function (ClientRequest $request) {
        $url = preg_replace('#^https?://#', '', $request->url());

        foreach (app('tests.provider_routes') as $pattern => $response) {
            if (Str::is($pattern, $url) || Str::is($pattern, strtok($url, '?'))) {
                return $response instanceof Closure ? $response($request) : $response;
            }
        }

        return Http::response(['status' => false, 'message' => 'Unexpected request in test'], 418);
    });
}

/** A school with a pending new-subscription billing action (and so an invoice) for the Starter plan. */
function pendingSubscriptionInvoice(School $school, string $monthly = '300.00'): Invoice
{
    pricePlan('starter', $monthly);
    $action = inPlatform(fn () => app(SubscriptionService::class)->subscribe(subscriptionAdmin(), $school, planByCode('starter'), BillingFrequency::Monthly));

    return invoiceFor($action);
}

function invoiceFor(SubscriptionBillingAction $action): Invoice
{
    return inPlatform(fn () => Invoice::query()->where('subscription_billing_action_id', $action->getKey())->firstOrFail());
}

function paymentOf(Invoice $invoice): ?Payment
{
    return inPlatform(fn () => Payment::query()->where('invoice_id', $invoice->getKey())->first());
}

function lastAttempt(Invoice $invoice): ?PaymentAttempt
{
    return inPlatform(fn () => PaymentAttempt::query()->whereHas('payment', fn ($q) => $q->where('invoice_id', $invoice->getKey()))->latest('id')->first());
}

/** A Paystack /transaction/verify response. */
function paystackTransaction(string $reference, int $amountMinor, string $status = 'success', string $currency = 'GHS', array $metadata = []): array
{
    return [
        'status' => true,
        'message' => 'Verification successful',
        'data' => [
            'id' => 4099260516,
            'status' => $status,
            'reference' => $reference,
            'amount' => $amountMinor,
            'currency' => $currency,
            'channel' => 'mobile_money',
            'gateway_response' => $status === 'success' ? 'Approved' : 'Declined',
            'paid_at' => $status === 'success' ? now()->toIso8601String() : null,
            'metadata' => $metadata,
        ],
    ];
}

function paystackInitialized(string $url = 'https://checkout.paystack.com/fake-access-code'): array
{
    return ['status' => true, 'message' => 'Authorization URL created', 'data' => ['authorization_url' => $url, 'access_code' => 'fake-access-code', 'reference' => 'x']];
}

/** Signs a body the way Paystack's current scheme does: HMAC-SHA512 of "{t}.{body}" with the signing secret. */
function paystackSignature(string $body, ?int $timestamp = null, string $secret = TEST_PAYSTACK_WEBHOOK_SECRET): string
{
    $timestamp ??= time();

    return "t={$timestamp},v1=key_1:".hash_hmac('sha512', $timestamp.'.'.$body, $secret);
}

function paystackWebhook(string $event, string $reference, int $amountMinor, string $status = 'success'): string
{
    return json_encode(['event' => $event, 'data' => ['id' => 4099260516, 'reference' => $reference, 'status' => $status, 'amount' => $amountMinor, 'currency' => 'GHS', 'channel' => 'card']]);
}

function flutterwaveTransaction(string $txRef, string $amount, string $status = 'successful', string $currency = 'GHS', int $id = 288200108): array
{
    return [
        'status' => 'success',
        'message' => 'Transaction fetched successfully',
        'data' => [
            'id' => $id, 'tx_ref' => $txRef, 'amount' => (float) $amount, 'currency' => $currency, 'status' => $status,
            'payment_type' => 'mobilemoneygh', 'processor_response' => 'Approved', 'created_at' => now()->toIso8601String(), 'meta' => null,
        ],
    ];
}

/**
 * Pays an invoice end to end through the real services, with the provider faked: checkout, then a provider-confirmed
 * success verified server-side. Returns the payment.
 */
function payInvoice(Invoice $invoice, User $payer, int $paystackTransactionId = 4099260516): Payment
{
    providerApi([
        'api.paystack.co/transaction/initialize' => Http::response(paystackInitialized()),
        'api.paystack.co/transaction/verify/*' => function (ClientRequest $request) use ($invoice, $paystackTransactionId) {
            $response = paystackTransaction(basename($request->url()), (int) Money::of($invoice->amount, $invoice->currency)->minor());
            $response['data']['id'] = $paystackTransactionId;

            return Http::response($response);
        },
    ]);

    $school = School::query()->findOrFail($invoice->school_id);

    return inSchool($school, function () use ($invoice, $payer) {
        app(PaymentService::class)->checkout($payer, $invoice, 'paystack', null);
        $payment = Payment::query()->where('invoice_id', $invoice->getKey())->firstOrFail();

        return app(PaymentVerificationService::class)->verifyPayment($payment, 'test');
    });
}
