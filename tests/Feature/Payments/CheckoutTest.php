<?php

use App\Enums\Payments\InvoiceStatus;
use App\Enums\Payments\PaymentAttemptStatus;
use App\Enums\Payments\PaymentStatus;
use App\Enums\SchoolRole;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Payments\Receipt;
use App\Services\Subscriptions\BillingActionService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    configurePaymentProviders();
    $this->bright = $this->fixture['bright'];
    $this->school = 'http://brightfuture.platform.test/school';
    $this->accountant = schoolManager($this->bright, SchoolRole::Accountant);
});

it('issues an invoice for every billing action with a snapshot of the school and item', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);

    expect($invoice->status)->toBe(InvoiceStatus::Issued)
        ->and($invoice->amount)->toBe('300.00')
        ->and($invoice->currency)->toBe('GHS')
        ->and($invoice->purpose->value)->toBe('initial_subscription')
        ->and($invoice->number)->toStartWith('INV-')
        ->and($invoice->snapshot['billed_to']['school_name'])->toBe('Bright Future Academy')
        ->and($invoice->snapshot['items'][0]['amount'])->toBe('300.00')
        ->and($invoice->due_at->isFuture())->toBeTrue();
});

it('starts a Paystack checkout with the server-side amount and ignores amounts from the browser', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    providerApi(['api.paystack.co/transaction/initialize' => Http::response(paystackInitialized())]);

    $this->actingAs($this->accountant)
        ->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack', 'method' => 'mobile_money', 'amount' => '1.00', 'currency' => 'USD'])
        ->assertRedirect('https://checkout.paystack.com/fake-access-code');

    Http::assertSent(function (ClientRequest $request) {
        return $request->url() === 'https://api.paystack.co/transaction/initialize'
            && $request['amount'] === '30000'
            && $request['currency'] === 'GHS'
            && $request['channels'] === ['mobile_money']
            && str_starts_with($request['reference'], 'PAY-')
            && $request->hasHeader('Authorization', 'Bearer '.TEST_PAYSTACK_SECRET)
            && str_contains($request['callback_url'], '/school/billing/payments/');
    });

    $attempt = lastAttempt($invoice);
    expect($attempt->status)->toBe(PaymentAttemptStatus::Pending)
        ->and($attempt->provider)->toBe('paystack')
        ->and(paymentOf($invoice)->amount)->toBe('300.00')
        ->and($invoice->refresh()->status)->toBe(InvoiceStatus::Pending);
});

it('does not trust the return URL: the payment is applied only after the provider confirms it', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    providerApi(['api.paystack.co/transaction/initialize' => Http::response(paystackInitialized())]);
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack']);
    $attempt = lastAttempt($invoice);
    $payment = paymentOf($invoice);

    // The provider still reports the checkout as not completed: reaching the return URL changes nothing.
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000, 'abandoned'))]);
    $this->actingAs($this->accountant)->get("{$this->school}/billing/payments/{$payment->public_id}/return?trxref={$attempt->reference}&reference={$attempt->reference}")
        ->assertInertia(fn (Assert $page) => $page->component('school/billing/payment')->where('payment.status', 'pending')->where('returned', true));
    expect(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::PendingPayment);

    // Confirmed by the provider: applied once, invoice paid, receipt issued.
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000, 'success', 'GHS', ['payment_reference' => $payment->reference]))]);
    $this->travel(11)->seconds();
    $this->actingAs($this->accountant)->get("{$this->school}/billing/payments/{$payment->public_id}/return")
        ->assertInertia(fn (Assert $page) => $page->where('payment.status', 'successful')->whereNot('payment.receiptId', null));

    expect(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::Active)
        ->and($invoice->refresh()->status)->toBe(InvoiceStatus::Paid)
        ->and(paymentOf($invoice)->fulfilled_at)->not->toBeNull()
        ->and(inPlatform(fn () => Receipt::query()->count()))->toBe(1);
});

it('flags an amount mismatch for review instead of activating anything', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    providerApi(['api.paystack.co/transaction/initialize' => Http::response(paystackInitialized())]);
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack']);
    $attempt = lastAttempt($invoice);

    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 100, 'success'))]);
    $this->actingAs($this->accountant)->get("{$this->school}/billing/payments/".paymentOf($invoice)->public_id.'/return');

    $payment = paymentOf($invoice);
    expect($payment->review_status)->toBe('review')
        ->and($payment->review_reason)->toContain('Amount mismatch')
        ->and($payment->status)->not->toBe(PaymentStatus::Successful)
        ->and(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::PendingPayment)
        ->and(inPlatform(fn () => Receipt::query()->count()))->toBe(0);
});

it('flags a currency mismatch for review', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    providerApi(['api.paystack.co/transaction/initialize' => Http::response(paystackInitialized())]);
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack']);
    $attempt = lastAttempt($invoice);

    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000, 'success', 'NGN'))]);
    $this->actingAs($this->accountant)->get("{$this->school}/billing/payments/".paymentOf($invoice)->public_id.'/return');

    expect(paymentOf($invoice)->review_reason)->toContain('Currency mismatch')
        ->and(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::PendingPayment);
});

it('lets the school switch provider when the first one cannot be reached', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    providerApi([
        'api.paystack.co/*' => fn () => throw new ConnectionException('cURL error 7: Failed to connect to api.paystack.co'),
        'api.flutterwave.com/v3/payments' => Http::response(['status' => 'success', 'message' => 'Hosted Link', 'data' => ['link' => 'https://checkout.flutterwave.com/v3/hosted/pay/fake']]),
    ]);

    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack'])
        ->assertSessionHasErrors(['provider' => 'Paystack could not be reached. Try again, or choose another payment provider.']);
    expect(lastAttempt($invoice)->status)->toBe(PaymentAttemptStatus::Failed);

    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'flutterwave', 'method' => 'mobile_money'])
        ->assertRedirect('https://checkout.flutterwave.com/v3/hosted/pay/fake');

    Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://api.flutterwave.com/v3/payments'
        && $r['amount'] === '300.00' && $r['currency'] === 'GHS' && $r['payment_options'] === 'mobilemoneyghana' && str_ends_with($r['tx_ref'], '-2'));
    expect(lastAttempt($invoice)->provider)->toBe('flutterwave');
});

it('keeps the same provider and reference while a checkout is pending', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    providerApi([
        'api.paystack.co/transaction/initialize' => Http::response(paystackInitialized()),
        'api.paystack.co/transaction/verify/*' => fn (ClientRequest $r) => Http::response(paystackTransaction(basename($r->url()), 30000, 'ongoing')),
    ]);
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack']);

    // Continuing with the same provider reuses the checkout; no second transaction is created.
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack'])
        ->assertRedirect('https://checkout.paystack.com/fake-access-code');
    // Another provider is refused while the first checkout may still complete.
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'flutterwave'])
        ->assertSessionHasErrors('provider');

    Http::assertSentCount(3); // one initialize, two verifications
    expect(inPlatform(fn () => paymentOf($invoice)->attempts()->count()))->toBe(1);
});

it('verifies an attempt with an unknown outcome before allowing another one', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    providerApi(['api.paystack.co/transaction/initialize' => Http::response(['status' => false, 'message' => 'Server error'], 502)]);

    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack'])
        ->assertSessionHasErrors('provider');
    expect(lastAttempt($invoice)->status)->toBe(PaymentAttemptStatus::Unknown);

    // The provider is still unreachable for verification: no new attempt yet.
    providerApi(['api.paystack.co/*' => Http::response([], 503)]);
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'flutterwave'])
        ->assertSessionHasErrors('payment');

    // The provider has no record of it: the attempt failed and a new one (with any provider) is allowed.
    providerApi([
        'api.paystack.co/transaction/verify/*' => Http::response(['status' => false, 'message' => 'Transaction reference not found'], 400),
        'api.flutterwave.com/v3/payments' => Http::response(['status' => 'success', 'data' => ['link' => 'https://checkout.flutterwave.com/v3/hosted/pay/fake2']]),
    ]);
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'flutterwave'])
        ->assertRedirect('https://checkout.flutterwave.com/v3/hosted/pay/fake2');
    expect(inPlatform(fn () => paymentOf($invoice)->attempts()->pluck('status')->map->value->all()))->toBe(['failed', 'pending']);
});

it('marks a declined payment as failed and allows a retry', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    providerApi(['api.paystack.co/transaction/initialize' => Http::response(paystackInitialized())]);
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack']);
    $attempt = lastAttempt($invoice);

    providerApi([
        'api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000, 'failed')),
        'api.paystack.co/transaction/initialize' => Http::response(paystackInitialized('https://checkout.paystack.com/retry')),
    ]);
    $this->actingAs($this->accountant)->get("{$this->school}/billing/payments/".paymentOf($invoice)->public_id.'/return')
        ->assertInertia(fn (Assert $page) => $page->where('payment.status', 'failed')->where('invoicePayable', true));
    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Issued);

    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack'])
        ->assertRedirect('https://checkout.paystack.com/retry');
});

it('refuses checkout to users without subscription.pay, for other schools and for paid or cancelled invoices', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    providerApi([]);
    $teacher = schoolManager($this->bright, SchoolRole::Teacher);

    $this->actingAs($teacher)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack'])->assertForbidden();
    $royalAccountant = schoolManager($this->fixture['royal'], SchoolRole::Accountant);
    $this->actingAs($royalAccountant)->post("http://royalacademy.platform.test/school/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack'])->assertNotFound();
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'stripe'])->assertSessionHasErrors('provider');
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack', 'method' => 'bank_transfer'])->assertSessionHasErrors('method');

    inPlatform(fn () => app(BillingActionService::class)->cancel($invoice->billingAction()->first(), 'test'));
    expect($invoice->refresh()->status)->toBe(InvoiceStatus::Cancelled);
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack'])->assertSessionHasErrors('payment');

    Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), 'paystack.co') || str_contains($r->url(), 'flutterwave.com'));
});

it('offers no online payment when no provider is configured', function () {
    configurePaymentProviders(false, false);
    $invoice = pendingSubscriptionInvoice($this->bright);

    $this->actingAs($this->accountant)->get("{$this->school}/billing")
        ->assertInertia(fn (Assert $page) => $page->component('school/billing/index')->where('paymentsAvailable', false)->has('invoices', 1));
    $this->actingAs($this->accountant)->get("{$this->school}/billing/invoices/{$invoice->public_id}")
        ->assertInertia(fn (Assert $page) => $page->component('school/billing/invoice')->has('providers', 0));
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack'])->assertSessionHasErrors('provider');
});
