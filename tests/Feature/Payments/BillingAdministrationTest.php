<?php

use App\Enums\Payments\InvoiceStatus;
use App\Enums\Payments\PaymentAttemptStatus;
use App\Enums\Payments\PaymentStatus;
use App\Enums\Payments\RefundStatus;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Payments\PaymentAttempt;
use App\Models\Payments\Receipt;
use App\Models\Payments\Refund;
use App\Services\Payments\PaymentVerificationService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    configurePaymentProviders();
    $this->bright = $this->fixture['bright'];
    $this->platform = 'http://admin.platform.test/platform';
    $this->school = 'http://brightfuture.platform.test/school';
    $this->accountant = schoolManager($this->bright, SchoolRole::Accountant);
    $this->billing = makePlatformUser(PlatformRole::BillingAdministrator);
});

it('refunds part of a payment, then the rest, and never more than was paid', function () {
    $payment = payInvoice(pendingSubscriptionInvoice($this->bright), $this->accountant);
    $periodEnd = subscriptionOf($this->bright)->current_period_end;
    providerApi([
        'api.paystack.co/refund' => fn (ClientRequest $r) => Http::response(['status' => true, 'message' => 'Refund has been queued for processing', 'data' => ['id' => random_int(1000, 9999), 'status' => 'processed']]),
    ]);

    $this->actingAs($this->billing)->post("{$this->platform}/billing/payments/{$payment->public_id}/refunds", ['amount' => '100.00', 'reason' => 'Goodwill credit'])->assertSessionHas('success');
    Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://api.paystack.co/refund' && $r['amount'] === '10000' && $r['transaction'] === '4099260516');
    expect($payment->refresh()->status)->toBe(PaymentStatus::PartiallyRefunded)->and($payment->refunded_amount)->toBe('100.00');

    $this->actingAs($this->billing)->post("{$this->platform}/billing/payments/{$payment->public_id}/refunds", ['amount' => '200.01', 'reason' => 'Too much'])->assertSessionHasErrors('amount');
    $this->actingAs($this->billing)->post("{$this->platform}/billing/payments/{$payment->public_id}/refunds", ['amount' => '200.00', 'reason' => 'Remainder'])->assertSessionHas('success');

    expect($payment->refresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($payment->refunded_amount)->toBe('300.00')
        ->and(inPlatform(fn () => Refund::query()->where('status', RefundStatus::Processed->value)->count()))->toBe(2);
    // Refunds never change entitlements automatically.
    expect(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::Active)
        ->and(subscriptionOf($this->bright)->current_period_end->equalTo($periodEnd))->toBeTrue();

    $this->actingAs($this->billing)->post("{$this->platform}/billing/payments/{$payment->public_id}/refunds", ['amount' => '1.00', 'reason' => 'Again'])->assertSessionHasErrors('amount');
});

it('allows only one open refund per payment and records provider rejections', function () {
    $payment = payInvoice(pendingSubscriptionInvoice($this->bright), $this->accountant);
    providerApi(['api.paystack.co/refund' => Http::response(['status' => true, 'data' => ['id' => 77, 'status' => 'pending']])]);

    $this->actingAs($this->billing)->post("{$this->platform}/billing/payments/{$payment->public_id}/refunds", ['amount' => '50.00', 'reason' => 'First refund']);
    $this->actingAs($this->billing)->post("{$this->platform}/billing/payments/{$payment->public_id}/refunds", ['amount' => '50.00', 'reason' => 'Second refund'])
        ->assertSessionHasErrors(['amount' => 'A refund for this payment is already in progress.']);
    expect(inPlatform(fn () => Refund::query()->count()))->toBe(1)->and($payment->refresh()->refunded_amount)->toBe('0.00');

    // The provider later reports it processed.
    $refund = inPlatform(fn () => Refund::query()->sole());
    providerApi(['api.paystack.co/refund/77' => Http::response(['status' => true, 'data' => ['id' => 77, 'status' => 'processed']])]);
    $this->actingAs($this->billing)->post("{$this->platform}/billing/refunds/{$refund->public_id}/refresh")->assertSessionHas('success');
    expect($payment->refresh()->refunded_amount)->toBe('50.00');

    providerApi(['api.paystack.co/refund' => Http::response(['status' => false, 'message' => 'Transaction has been fully reversed'], 400)]);
    $this->actingAs($this->billing)->post("{$this->platform}/billing/payments/{$payment->public_id}/refunds", ['amount' => '10.00', 'reason' => 'Rejected one'])->assertSessionHas('error');
    expect(inPlatform(fn () => Refund::query()->latest('id')->first()->status))->toBe(RefundStatus::Failed)
        ->and($payment->refresh()->refunded_amount)->toBe('50.00');
});

it('limits refunds and reconciliation to the right platform permissions', function () {
    $payment = payInvoice(pendingSubscriptionInvoice($this->bright), $this->accountant);
    $support = makePlatformUser(PlatformRole::SupportAdministrator);
    $saas = makePlatformUser(PlatformRole::SaasAdministrator);
    providerApi([]);

    $this->actingAs($support)->get("{$this->platform}/billing")->assertForbidden();
    $this->actingAs($saas)->get("{$this->platform}/billing")->assertOk();
    $this->actingAs($saas)->post("{$this->platform}/billing/payments/{$payment->public_id}/refunds", ['amount' => '1.00', 'reason' => 'Not allowed'])->assertForbidden();
    $this->actingAs($saas)->post("{$this->platform}/billing/payments/{$payment->public_id}/verify")->assertForbidden();
    $this->actingAs($this->accountant)->get('http://brightfuture.platform.test/platform/billing')->assertNotFound();
    // Schools have no refund route at all.
    $this->actingAs($this->accountant)->post("{$this->school}/billing/payments/{$payment->public_id}/refunds")->assertNotFound();

    Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), '/refund'));
});

it('verifies a payment with the provider on request and never marks one paid without it', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    providerApi(['api.paystack.co/transaction/initialize' => Http::response(paystackInitialized())]);
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack']);
    $payment = paymentOf($invoice);
    $attempt = lastAttempt($invoice);

    // The provider has not confirmed it: verification changes nothing.
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000, 'ongoing'))]);
    $this->actingAs($this->billing)->post("{$this->platform}/billing/payments/{$payment->public_id}/verify")->assertSessionHas('success');
    expect(paymentOf($invoice)->status)->toBe(PaymentStatus::Processing);

    // Confirmed by the provider (the webhook was missed): verification applies it.
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000))]);
    $this->actingAs($this->billing)->post("{$this->platform}/billing/payments/{$payment->public_id}/verify")->assertSessionHas('success');
    expect(paymentOf($invoice)->status)->toBe(PaymentStatus::Successful)
        ->and(subscriptionOf($this->bright)->status)->toBe(SubscriptionStatus::Active);

    // There is no route that sets a status directly.
    $this->actingAs($this->billing)->put("{$this->platform}/billing/payments/{$payment->public_id}", ['status' => 'successful'])->assertStatus(405);
});

it('flags a second successful attempt as a duplicate without applying it again', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    $payment = payInvoice($invoice, $this->accountant);
    $periodEnd = subscriptionOf($this->bright)->current_period_end;

    // An older attempt that the customer also completed (e.g. two browser tabs) is confirmed later.
    $duplicate = inPlatform(function () use ($payment) {
        $attempt = (new PaymentAttempt)->forceFill([
            'school_id' => $payment->school_id, 'payment_id' => $payment->id, 'attempt_number' => 2, 'provider' => 'paystack',
            'reference' => $payment->reference.'-2', 'status' => PaymentAttemptStatus::Pending, 'started_at' => now(),
        ]);
        $attempt->save();

        return $attempt;
    });
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($duplicate->reference, 30000))]);
    inPlatform(fn () => app(PaymentVerificationService::class)->verifyAttempt($duplicate, 'test'));

    expect($payment->refresh()->review_status)->toBe('review')
        ->and($payment->review_reason)->toContain('Duplicate payment')
        ->and(subscriptionOf($this->bright)->current_period_end->equalTo($periodEnd))->toBeTrue()
        ->and(inPlatform(fn () => Receipt::query()->count()))->toBe(1);

    $this->actingAs($this->billing)->get("{$this->platform}/billing/reconciliation")
        ->assertInertia(fn (Assert $page) => $page->component('platform/billing/reconciliation')->has('review', 1)->has('duplicates', 1));
    $this->actingAs($this->billing)->post("{$this->platform}/billing/payments/{$payment->public_id}/resolve", ['note' => 'Refunded the duplicate in the dashboard'])->assertSessionHas('success');
    expect($payment->refresh()->review_status)->toBe('resolved')->and($payment->status)->toBe(PaymentStatus::Successful);
});

it('renders the platform billing screens from real records only', function () {
    $this->actingAs($this->billing)->get("{$this->platform}/billing")
        ->assertInertia(fn (Assert $page) => $page->component('platform/billing/index')->has('collected', 0)->has('recent', 0)->has('providers', 2));

    $payment = payInvoice(pendingSubscriptionInvoice($this->bright), $this->accountant);

    $this->actingAs($this->billing)->get("{$this->platform}/billing")
        ->assertInertia(fn (Assert $page) => $page->where('collected.0.amount', '300.00')->where('collected.0.currency', 'GHS')->has('recent', 1));
    $this->actingAs($this->billing)->get("{$this->platform}/billing/payments?q=Bright")
        ->assertInertia(fn (Assert $page) => $page->component('platform/billing/payments')->where('payments.meta.total', 1)->where('payments.data.0.status', 'successful'));
    $this->actingAs($this->billing)->get("{$this->platform}/billing/payments?status=bogus")->assertSessionHasErrors('status');
    $this->actingAs($this->billing)->get("{$this->platform}/billing/payments/{$payment->public_id}")
        ->assertInertia(fn (Assert $page) => $page->component('platform/billing/payment')->has('attempts', 1)->where('can.refund', true)->where('can.reconcile', true));
    $this->actingAs($this->billing)->get("{$this->platform}/billing/invoices")
        ->assertInertia(fn (Assert $page) => $page->component('platform/billing/invoices')->where('invoices.data.0.status', 'paid'));
    $this->actingAs($this->billing)->get("{$this->platform}/billing/refunds")->assertInertia(fn (Assert $page) => $page->component('platform/billing/refunds')->where('refunds.meta.total', 0));
});

it('shows provider status without any credential', function () {
    $response = $this->actingAs($this->billing)->get("{$this->platform}/billing/providers");

    $response->assertInertia(fn (Assert $page) => $page->component('platform/billing/providers')
        ->where('providers.0.name', 'paystack')->where('providers.0.configured', true)->where('providers.0.mode', 'test')
        ->where('providers.0.webhookUrl', 'http://admin.platform.test/webhooks/payments/paystack'));

    foreach ([TEST_PAYSTACK_SECRET, TEST_PAYSTACK_WEBHOOK_SECRET, TEST_FLUTTERWAVE_SECRET, TEST_FLUTTERWAVE_HASH, 'pk_test_fake'] as $secret) {
        expect($response->getContent())->not->toContain($secret);
    }
});

it('lets billing managers choose the default provider and switch providers off', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);

    $this->actingAs($this->billing)->put("{$this->platform}/billing/providers", [
        'default_provider' => 'flutterwave', 'allow_provider_choice' => false, 'enabled' => ['paystack' => true, 'flutterwave' => true],
    ])->assertSessionHas('success');

    $this->actingAs($this->accountant)->get("{$this->school}/billing/invoices/{$invoice->public_id}")
        ->assertInertia(fn (Assert $page) => $page->component('school/billing/invoice')->has('providers', 1)->where('providers.0.name', 'flutterwave'));

    $this->actingAs($this->billing)->put("{$this->platform}/billing/providers", [
        'default_provider' => 'flutterwave', 'allow_provider_choice' => true, 'enabled' => ['paystack' => false, 'flutterwave' => true],
    ]);
    $this->actingAs($this->accountant)->get("{$this->school}/billing/invoices/{$invoice->public_id}")
        ->assertInertia(fn (Assert $page) => $page->has('providers', 1)->where('providers.0.name', 'flutterwave'));

    $this->actingAs(makePlatformUser(PlatformRole::SaasAdministrator))->put("{$this->platform}/billing/providers", [
        'default_provider' => 'paystack', 'allow_provider_choice' => true, 'enabled' => ['paystack' => true],
    ])->assertForbidden();
});

it('serves invoice and receipt PDFs only to the owning school and platform billing users', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    payInvoice($invoice, $this->accountant);
    $receipt = inPlatform(fn () => Receipt::query()->sole());

    $pdf = $this->actingAs($this->accountant)->get("{$this->school}/billing/invoices/{$invoice->public_id}/pdf");
    $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-1.4')->toContain($invoice->number);

    $this->actingAs($this->accountant)->get("{$this->school}/billing/receipts/{$receipt->public_id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->actingAs($this->billing)->get("{$this->platform}/billing/receipts/{$receipt->public_id}/pdf")->assertOk();

    $royal = schoolManager($this->fixture['royal'], SchoolRole::Accountant);
    $this->actingAs($royal)->get("http://royalacademy.platform.test/school/billing/invoices/{$invoice->public_id}/pdf")->assertNotFound();
    $this->actingAs($royal)->get("http://royalacademy.platform.test/school/billing/receipts/{$receipt->public_id}/pdf")->assertNotFound();
    $this->actingAs(schoolManager($this->bright, SchoolRole::Teacher))->get("{$this->school}/billing")->assertForbidden();
});

it('shows the school its invoices, payments and receipts', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    $this->actingAs($this->accountant)->get("{$this->school}/billing")
        ->assertInertia(fn (Assert $page) => $page->component('school/billing/index')->where('paymentsAvailable', true)
            ->where('outstanding.0.amount', '300.00')->where('invoices.0.payable', true)->where('can.pay', true));

    payInvoice($invoice, $this->accountant);

    $this->actingAs($this->accountant)->get("{$this->school}/billing")
        ->assertInertia(fn (Assert $page) => $page->has('outstanding', 0)->has('payments', 1)->has('receipts', 1)->where('invoices.0.status', 'paid'));
    $this->actingAs($this->accountant)->get("{$this->school}/subscription")
        ->assertInertia(fn (Assert $page) => $page->component('school/subscription/index')->where('paymentsAvailable', true));
});

it('expires abandoned checkouts, marks overdue invoices and is safe to re-run', function () {
    $invoice = pendingSubscriptionInvoice($this->bright);
    providerApi(['api.paystack.co/transaction/initialize' => Http::response(paystackInitialized())]);
    $this->actingAs($this->accountant)->post("{$this->school}/billing/invoices/{$invoice->public_id}/pay", ['provider' => 'paystack']);
    $attempt = lastAttempt($invoice);
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($attempt->reference, 30000, 'abandoned'))]);

    $this->travel(8)->days();
    expect(Artisan::call('payments:process'))->toBe(0);

    expect(lastAttempt($invoice)->status)->toBe(PaymentAttemptStatus::Expired)
        ->and(paymentOf($invoice)->status)->toBe(PaymentStatus::Expired)
        ->and($invoice->refresh()->status)->toBe(InvoiceStatus::Overdue);

    expect(Artisan::call('payments:process'))->toBe(0)
        ->and($invoice->refresh()->status)->toBe(InvoiceStatus::Overdue)
        ->and(Artisan::call('payments:process', ['--only' => ['nonsense']]))->not->toBe(0);
});
