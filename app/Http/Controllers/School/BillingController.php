<?php

namespace App\Http\Controllers\School;

use App\Enums\Payments\InvoiceStatus;
use App\Http\Controllers\Controller;
use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\Receipt;
use App\Models\Subscriptions\SchoolSubscription;
use App\Services\Payments\BillingDocuments;
use App\Services\Payments\BillingPresenter;
use App\Services\Payments\PaymentService;
use App\Services\Payments\PaymentVerificationService;
use App\Services\Subscriptions\SubscriptionPresenter;
use App\Services\Tenancy\SchoolContext;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The school's billing: invoices, online payment through a provider-hosted checkout, payment status, receipts.
 * The amount always comes from the invoice; the browser only picks a provider and method. Returning from the
 * provider never marks anything paid by itself: the payment is verified with the provider's API first.
 */
class BillingController extends Controller
{
    public function __construct(private readonly SchoolContext $context, private readonly BillingPresenter $presenter) {}

    public function index(Request $request, PaymentService $paymentService, SubscriptionPresenter $subscriptions): Response
    {
        Gate::authorize('viewAny', Payment::class);
        $school = $this->context->schoolOrFail();
        $subscription = SchoolSubscription::query()->with(['school', 'plan'])->first();

        $invoices = Invoice::query()->with(['payment', 'receipt'])->latest('issued_at')->latest('id')->limit(100)->get();
        $payments = Payment::query()->with(['invoice', 'receipt'])->latest('id')->limit(50)->get();
        $receipts = Receipt::query()->latest('issued_at')->limit(50)->get();

        return Inertia::render('school/billing/index', [
            'school' => ['name' => $school->name, 'currency' => $school->currency],
            'subscription' => $subscription ? $subscriptions->summary($subscription) : null,
            'invoices' => $invoices->map(fn (Invoice $i) => $this->presenter->invoice($i))->values(),
            'payments' => $payments->map(fn (Payment $p) => $this->presenter->payment($p))->values(),
            'receipts' => $receipts->map(fn (Receipt $r) => $this->presenter->receipt($r))->values(),
            'outstanding' => $invoices->filter(fn (Invoice $i) => $i->status->isPayable())->groupBy('currency')
                ->map(fn ($group, $currency) => ['currency' => $currency, 'amount' => $group->reduce(fn ($carry, Invoice $i) => $carry->plus($i->money()), Money::zero($currency))->amount()])->values(),
            'paymentsAvailable' => $paymentService->paymentsAvailable($school->currency ?: 'GHS'),
            'can' => ['pay' => $request->user()->can('subscription.pay')],
        ]);
    }

    public function invoice(Request $request, Invoice $invoice, PaymentService $payments): Response
    {
        Gate::authorize('view', $invoice);
        $invoice->load(['payment', 'receipt']);
        $payment = $invoice->payment;

        return Inertia::render('school/billing/invoice', [
            'invoice' => $this->presenter->invoice($invoice),
            'payment' => $payment ? $this->presenter->payment($payment->load(['invoice', 'receipt'])) : null,
            'attempts' => $payment ? $payment->attempts()->get()->map(fn ($a) => $this->presenter->attempt($a))->values() : [],
            'providers' => $invoice->status->isPayable() ? $payments->options($invoice) : [],
            'can' => ['pay' => $request->user()->can('pay', $invoice)],
        ]);
    }

    /** Starts or continues a hosted checkout and sends the browser to the provider. */
    public function pay(Request $request, Invoice $invoice, PaymentService $payments): HttpResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'string', 'max:20'],
            'method' => ['nullable', 'string', 'max:30'],
        ]);

        $attempt = $payments->checkout($request->user(), $invoice, $data['provider'], $data['method'] ?? null);

        return Inertia::location((string) $attempt->checkout_url);
    }

    /**
     * Where the provider sends the customer back. Query parameters from the provider are ignored: the payment's own
     * attempts are verified with the provider's API, and the page shows what that verification says.
     */
    public function return(Request $request, Payment $payment, PaymentVerificationService $verification): Response
    {
        Gate::authorize('view', $payment);
        $payment = $this->verifyThrottled($payment, $verification);

        return $this->status($payment, true);
    }

    public function show(Payment $payment): Response
    {
        Gate::authorize('view', $payment);

        return $this->status($payment, false);
    }

    public function refresh(Payment $payment, PaymentVerificationService $verification): RedirectResponse
    {
        Gate::authorize('view', $payment);
        $this->verifyThrottled($payment, $verification);

        return back();
    }

    public function invoicePdf(Invoice $invoice, BillingDocuments $documents): HttpResponse
    {
        Gate::authorize('view', $invoice);

        return $this->pdf($documents->invoice($invoice), "invoice-{$invoice->number}.pdf");
    }

    public function receiptPdf(Receipt $receipt, BillingDocuments $documents): HttpResponse
    {
        Gate::authorize('view', $receipt);

        return $this->pdf($documents->receipt($receipt), "receipt-{$receipt->number}.pdf");
    }

    private function status(Payment $payment, bool $returned): Response
    {
        $payment->load(['invoice', 'receipt']);

        return Inertia::render('school/billing/payment', [
            'payment' => $this->presenter->payment($payment),
            'attempts' => $payment->attempts()->get()->map(fn ($a) => $this->presenter->attempt($a))->values(),
            'returned' => $returned,
            'invoicePayable' => $payment->invoice !== null && $payment->invoice->status !== InvoiceStatus::Cancelled && $payment->invoice->status->isPayable(),
        ]);
    }

    /** At most one provider check per payment every 10 seconds from browser requests. */
    private function verifyThrottled(Payment $payment, PaymentVerificationService $verification): Payment
    {
        $key = 'payment-verify:'.$payment->getKey();

        if (RateLimiter::tooManyAttempts($key, 1)) {
            return $payment->refresh();
        }

        RateLimiter::hit($key, 10);

        return $verification->verifyPayment($payment, 'return');
    }

    private function pdf(string $content, string $filename): HttpResponse
    {
        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
