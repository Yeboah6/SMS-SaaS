<?php

namespace App\Http\Controllers\Platform;

use App\Enums\Payments\InvoiceStatus;
use App\Enums\Payments\PaymentAttemptStatus;
use App\Enums\Payments\PaymentStatus;
use App\Enums\Payments\RefundStatus;
use App\Enums\Payments\WebhookEventStatus;
use App\Http\Controllers\Controller;
use App\Models\Payments\Invoice;
use App\Models\Payments\Payment;
use App\Models\Payments\PaymentWebhookEvent;
use App\Models\Payments\Receipt;
use App\Models\Payments\Refund;
use App\Services\Payments\BillingDocuments;
use App\Services\Payments\BillingPresenter;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Payments\PaymentSettings;
use App\Services\Payments\ReconciliationService;
use App\Services\Payments\RefundService;
use App\Support\Money;
use App\Support\PaginatedProps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Platform billing: transactions, invoices, refunds, reconciliation and provider settings. Every figure comes from
 * recorded payments; there is no way here to mark a payment as paid by hand, only to re-verify with the provider.
 */
class BillingController extends Controller
{
    public function __construct(private readonly BillingPresenter $presenter) {}

    public function overview(PaymentGatewayManager $gateways): Response
    {
        Gate::authorize('viewAny', Payment::class);

        $collected = Payment::query()->whereIn('status', [PaymentStatus::Successful->value, PaymentStatus::PartiallyRefunded->value, PaymentStatus::Refunded->value])
            ->where('paid_at', '>=', now()->startOfMonth())
            ->select('currency', DB::raw('sum(amount) as total'), DB::raw('sum(refunded_amount) as refunded'), DB::raw('count(*) as count'))
            ->groupBy('currency')->get()
            ->map(fn ($row) => [
                'currency' => $row->currency,
                'amount' => Money::of((string) $row->total, $row->currency)->minus(Money::of((string) $row->refunded, $row->currency))->amount(),
                'count' => (int) $row->count,
            ])->values();

        $outstanding = Invoice::query()->whereIn('status', [InvoiceStatus::Issued->value, InvoiceStatus::Pending->value, InvoiceStatus::Overdue->value])
            ->select('currency', DB::raw('sum(amount) as total'), DB::raw('count(*) as count'))->groupBy('currency')->get()
            ->map(fn ($row) => ['currency' => $row->currency, 'amount' => Money::of((string) $row->total, $row->currency)->amount(), 'count' => (int) $row->count])->values();

        return Inertia::render('platform/billing/index', [
            'collected' => $collected,
            'outstanding' => $outstanding,
            'counts' => [
                'pending' => Payment::query()->whereIn('status', [PaymentStatus::Pending->value, PaymentStatus::Processing->value])->whereHas('attempts')->count(),
                'failed7d' => Payment::query()->whereIn('status', [PaymentStatus::Failed->value, PaymentStatus::Expired->value])->where('updated_at', '>=', now()->subDays(7))->count(),
                'review' => Payment::query()->where('review_status', 'review')->count(),
                'overdue' => Invoice::query()->where('status', InvoiceStatus::Overdue->value)->count(),
                'openRefunds' => Refund::query()->whereIn('status', [RefundStatus::Pending->value, RefundStatus::Processing->value])->count(),
                'webhookProblems' => PaymentWebhookEvent::query()->whereIn('status', [WebhookEventStatus::Failed->value, WebhookEventStatus::Unmatched->value])->count(),
            ],
            'providers' => $this->providerStatus($gateways, app(PaymentSettings::class)),
            'recent' => Payment::query()->with(['school:id,name,public_id', 'invoice', 'receipt'])->whereHas('attempts')->latest('id')->limit(10)->get()
                ->map(fn (Payment $p) => $this->presenter->payment($p, true))->values(),
        ]);
    }

    public function payments(Request $request): Response
    {
        Gate::authorize('viewAny', Payment::class);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(PaymentStatus::values())],
            'provider' => ['nullable', 'string', 'max:20'],
            'review' => ['nullable', 'in:review,resolved'],
        ]);
        $like = $this->like($filters['q'] ?? '');

        $query = Payment::query()->with(['school:id,name,public_id', 'invoice', 'receipt'])
            ->when($like, fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('reference', 'like', $like)
                ->orWhere('provider_reference', 'like', $like)->orWhere('provider_transaction_id', 'like', $like)
                ->orWhereHas('school', fn (Builder $s) => $s->where('name', 'like', $like)->orWhere('code', 'like', $like))
                ->orWhereHas('attempts', fn (Builder $a) => $a->where('reference', 'like', $like))))
            ->when($filters['status'] ?? null, fn (Builder $q, string $v) => $q->where('status', $v))
            ->when($filters['provider'] ?? null, fn (Builder $q, string $v) => $q->where('provider', $v))
            ->when($filters['review'] ?? null, fn (Builder $q, string $v) => $q->where('review_status', $v))
            ->latest('id');

        return Inertia::render('platform/billing/payments', [
            'payments' => PaginatedProps::from($query->paginate(20)->withQueryString(), fn (Payment $p) => $this->presenter->payment($p, true)),
            'filters' => ['q' => $filters['q'] ?? '', 'status' => $filters['status'] ?? '', 'provider' => $filters['provider'] ?? '', 'review' => $filters['review'] ?? ''],
            'statuses' => PaymentStatus::values(),
            'providers' => app(PaymentSettings::class)->providers(),
        ]);
    }

    public function payment(Request $request, Payment $payment): Response
    {
        Gate::authorize('view', $payment);
        $payment->load(['school:id,name,public_id', 'invoice', 'receipt']);
        $references = $payment->attempts()->pluck('reference');

        return Inertia::render('platform/billing/payment', [
            'payment' => $this->presenter->payment($payment, true),
            'invoice' => $payment->invoice ? $this->presenter->invoice($payment->invoice) : null,
            'receipt' => $payment->receipt ? $this->presenter->receipt($payment->receipt) : null,
            'attempts' => $payment->attempts()->get()->map(fn ($a) => $this->presenter->attempt($a))->values(),
            'refunds' => $payment->refunds()->with('requester:id,name')->latest('id')->get()->map(fn (Refund $r) => $this->presenter->refund($r))->values(),
            'events' => PaymentWebhookEvent::query()->whereIn('reference', $references)->latest('id')->limit(50)->get()
                ->map(fn (PaymentWebhookEvent $e) => $this->presenter->webhookEvent($e))->values(),
            'can' => [
                'reconcile' => $request->user()->can('reconcile', Payment::class),
                'refund' => $request->user()->can('refund', $payment)
                    && in_array($payment->status, [PaymentStatus::Successful, PaymentStatus::PartiallyRefunded], true),
            ],
        ]);
    }

    public function verify(Request $request, Payment $payment, ReconciliationService $reconciliation): RedirectResponse
    {
        $before = $payment->status;
        $payment = $reconciliation->verify($request->user(), $payment);

        return back()->with('success', $payment->status === $before
            ? "Checked with the provider: the payment is still {$payment->status->label()}."
            : "Checked with the provider: the payment is now {$payment->status->label()}.");
    }

    public function resolve(Request $request, Payment $payment, ReconciliationService $reconciliation): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']]);
        $reconciliation->resolveReview($request->user(), $payment, $data['note']);

        return back()->with('success', 'Review closed');
    }

    public function refund(Request $request, Payment $payment, RefundService $refunds): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'string', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $refund = $refunds->request($request->user(), $payment, $data['amount'], $data['reason']);

        return back()->with($refund->status === RefundStatus::Failed ? 'error' : 'success', match ($refund->status) {
            RefundStatus::Processed => "Refund {$refund->reference} processed",
            RefundStatus::Failed => "Refund {$refund->reference} failed: {$refund->failure_reason}",
            default => "Refund {$refund->reference} submitted; waiting for the provider to confirm",
        });
    }

    public function refreshRefund(Request $request, Refund $refund, RefundService $refunds): RedirectResponse
    {
        Gate::authorize('refund', $refund->payment()->firstOrFail());
        $refund = $refunds->refresh($refund);

        return back()->with('success', "Refund {$refund->reference} is {$refund->status->value}");
    }

    public function invoices(Request $request): Response
    {
        Gate::authorize('viewAny', Payment::class);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(InvoiceStatus::values())],
        ]);
        $like = $this->like($filters['q'] ?? '');

        $query = Invoice::query()->with(['school:id,name,public_id', 'payment', 'receipt'])
            ->when($like, fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('number', 'like', $like)
                ->orWhereHas('school', fn (Builder $s) => $s->where('name', 'like', $like)->orWhere('code', 'like', $like))))
            ->when($filters['status'] ?? null, fn (Builder $q, string $v) => $q->where('status', $v))
            ->latest('issued_at')->latest('id');

        return Inertia::render('platform/billing/invoices', [
            'invoices' => PaginatedProps::from($query->paginate(20)->withQueryString(), fn (Invoice $i) => $this->presenter->invoice($i, true)),
            'filters' => ['q' => $filters['q'] ?? '', 'status' => $filters['status'] ?? ''],
            'statuses' => InvoiceStatus::values(),
        ]);
    }

    public function refunds(Request $request): Response
    {
        Gate::authorize('viewAny', Payment::class);

        $filters = $request->validate(['status' => ['nullable', Rule::in(RefundStatus::values())]]);
        $query = Refund::query()->with(['payment.school:id,name,public_id', 'requester:id,name'])
            ->when($filters['status'] ?? null, fn (Builder $q, string $v) => $q->where('status', $v))
            ->latest('id');

        return Inertia::render('platform/billing/refunds', [
            'refunds' => PaginatedProps::from($query->paginate(20)->withQueryString(), fn (Refund $r) => $this->presenter->refund($r, true)),
            'filters' => ['status' => $filters['status'] ?? ''],
            'statuses' => RefundStatus::values(),
            'canRefund' => $request->user()->can('platform.billing.refund'),
        ]);
    }

    public function reconciliation(Request $request): Response
    {
        Gate::authorize('viewAny', Payment::class);
        $map = fn (Payment $p) => $this->presenter->payment($p, true);
        $with = ['school:id,name,public_id', 'invoice', 'receipt'];
        $stale = (int) config('payments.pending_attempt_minutes', 30);

        return Inertia::render('platform/billing/reconciliation', [
            'review' => Payment::query()->with($with)->where('review_status', 'review')->latest('id')->limit(50)->get()->map($map)->values(),
            'pending' => Payment::query()->with($with)->whereIn('status', [PaymentStatus::Pending->value, PaymentStatus::Processing->value])
                ->whereHas('attempts', fn (Builder $a) => $a->whereIn('status', [PaymentAttemptStatus::Pending->value, PaymentAttemptStatus::Unknown->value, PaymentAttemptStatus::Initializing->value])
                    ->where('started_at', '<', now()->subMinutes($stale)))
                ->latest('id')->limit(50)->get()->map($map)->values(),
            'failed' => Payment::query()->with($with)->whereIn('status', [PaymentStatus::Failed->value, PaymentStatus::Expired->value, PaymentStatus::Reversed->value])
                ->where('updated_at', '>=', now()->subDays(30))->latest('id')->limit(50)->get()->map($map)->values(),
            'duplicates' => Payment::query()->with($with)
                ->whereHas('attempts', fn (Builder $a) => $a->where('status', PaymentAttemptStatus::Successful->value), '>', 1)
                ->latest('id')->limit(50)->get()->map($map)->values(),
            'events' => PaymentWebhookEvent::query()->whereIn('status', [WebhookEventStatus::Unmatched->value, WebhookEventStatus::Failed->value, WebhookEventStatus::Rejected->value])
                ->latest('id')->limit(50)->get()->map(fn (PaymentWebhookEvent $e) => $this->presenter->webhookEvent($e))->values(),
            'openRefunds' => Refund::query()->with(['payment.school:id,name,public_id', 'requester:id,name'])->whereIn('status', [RefundStatus::Pending->value, RefundStatus::Processing->value])
                ->latest('id')->limit(50)->get()->map(fn (Refund $r) => $this->presenter->refund($r, true))->values(),
            'providers' => collect(app(PaymentSettings::class)->providers())->map(fn (string $p) => ['name' => $p, 'label' => app(PaymentGatewayManager::class)->get($p)->label()])->values(),
            'lookup' => $request->session()->get('lookup'),
            'can' => ['reconcile' => $request->user()->can('reconcile', Payment::class)],
        ]);
    }

    public function lookup(Request $request, ReconciliationService $reconciliation): RedirectResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'string', 'max:20'],
            'reference' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/'],
        ]);

        return back()->with('lookup', $reconciliation->lookup($request->user(), $data['provider'], $data['reference']));
    }

    public function retryEvent(Request $request, PaymentWebhookEvent $event, ReconciliationService $reconciliation): RedirectResponse
    {
        $reconciliation->retryWebhook($request->user(), $event);

        return back()->with('success', 'Event queued for processing');
    }

    public function providers(Request $request, PaymentGatewayManager $gateways, PaymentSettings $settings): Response
    {
        Gate::authorize('viewAny', Payment::class);

        return Inertia::render('platform/billing/providers', [
            'providers' => $this->providerStatus($gateways, $settings),
            'settings' => ['defaultProvider' => $settings->defaultProvider(), 'allowProviderChoice' => $settings->allowProviderChoice()],
            'can' => ['manage' => $request->user()->can('reconcile', Payment::class)],
        ]);
    }

    public function updateProviders(Request $request, PaymentSettings $settings): RedirectResponse
    {
        Gate::authorize('reconcile', Payment::class);
        $providers = $settings->providers();
        $data = $request->validate([
            'default_provider' => ['required', Rule::in($providers)],
            'allow_provider_choice' => ['required', 'boolean'],
            'enabled' => ['required', 'array'],
            'enabled.*' => ['boolean'],
        ]);

        $settings->update($request->user(), [
            'default_provider' => $data['default_provider'],
            'allow_provider_choice' => (bool) $data['allow_provider_choice'],
            'enabled' => collect($data['enabled'])->only($providers)->map(fn ($v) => (bool) $v)->all(),
        ]);

        return back()->with('success', 'Payment provider settings saved');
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

    /**
     * Provider status for administrators: configured or not, mode, problems, methods and the webhook URL to register.
     * Never includes keys or secrets, not even masked.
     *
     * @return array<int, array<string, mixed>>
     */
    private function providerStatus(PaymentGatewayManager $gateways, PaymentSettings $settings): array
    {
        return collect($gateways->all())->map(fn ($gateway, string $name) => [
            'name' => $name,
            'label' => $gateway->label(),
            'mode' => $gateway->mode(),
            'configured' => $gateway->isConfigured(),
            'problems' => $gateway->configurationProblems(),
            'enabled' => $settings->providerEnabled($name),
            'isDefault' => $settings->defaultProvider() === $name,
            'methods' => $gateway->supportedMethods('GHS'),
            'refunds' => $gateway->supportsRefunds(),
            'partialRefunds' => $gateway->supportsPartialRefunds(),
            'webhookUrl' => url('/webhooks/payments/'.$name),
        ])->values()->all();
    }

    private function like(string $term): ?string
    {
        $term = trim($term);

        return $term === '' ? null : '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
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
