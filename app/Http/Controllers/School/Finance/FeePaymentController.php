<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Finance\FeePaymentSource;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Finance\FeeRefundChannel;
use App\Enums\Finance\FeeRefundStatus;
use App\Enums\Finance\PaymentMethodType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\Finance\FeePaymentAllocation;
use App\Models\Finance\FeeRefund;
use App\Models\Inventory\InventorySale;
use App\Models\People\Student;
use App\Services\Finance\FeePaymentService;
use App\Services\Finance\FinanceDocuments;
use App\Services\Finance\PaymentMethodService;
use App\Support\Money;
use App\Support\PaginatedProps;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Payments received at the school (cash, Mobile Money, bank transfer, cheque…) and online payments confirmed by the
 * provider. A confirmed payment is never edited or deleted: mistakes are reversed and money given back is refunded,
 * each with a reason, and both are audited.
 */
class FeePaymentController extends Controller
{
    use PresentsFinance;

    public function __construct(private readonly FeePaymentService $payments, private readonly PaymentMethodService $methods) {}

    public function index(Request $request): Response
    {
        [$filters, $values] = $this->filters($request, [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(FeePaymentStatus::values())],
            'method' => ['nullable', Rule::in(PaymentMethodType::values())],
            'source' => ['nullable', Rule::in(FeePaymentSource::values())],
            'refund' => ['nullable', Rule::in([FeeRefundStatus::AwaitingProvider->value])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer'],
        ]);
        $like = ($filters['search'] ?? null) ? '%'.addcslashes($filters['search'], '%_\\').'%' : null;

        $payments = FeePayment::query()->with(['student:id,public_id,first_name,middle_name,last_name,admission_number,status', 'method:id,name', 'receiver:id,name'])
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('receipt_number', 'like', $like)->orWhere('transaction_reference', 'like', $like)
                ->orWhereHas('student', fn ($s) => $s->where('admission_number', 'like', $like)->orWhere('first_name', 'like', $like)->orWhere('last_name', 'like', $like))))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['method'] ?? null, fn ($q, $m) => $q->where('method_type', $m))
            ->when($filters['source'] ?? null, fn ($q, $s) => $q->where('source', $s))
            ->when($filters['refund'] ?? null, fn ($q) => $q->whereHas('refunds', fn ($r) => $r->awaitingProvider()))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('payment_date', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('payment_date', '<=', $d))
            ->orderByDesc('payment_date')->orderByDesc('id')->paginate(25)->withQueryString();

        return Inertia::render('school/finance/payments/index', [
            'payments' => PaginatedProps::from($payments, fn (FeePayment $p) => $this->row($p)),
            'filters' => $values,
            'options' => [
                'statuses' => FeePaymentStatus::options(), 'methods' => PaymentMethodType::options(), 'sources' => FeePaymentSource::options(),
                'refunds' => [['value' => FeeRefundStatus::AwaitingProvider->value, 'label' => 'Refund awaiting the provider']],
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        $student = $request->filled('student') ? Student::query()->where('public_id', (string) $request->query('student'))->first() : null;

        return Inertia::render('school/finance/payments/create', [
            'student' => $student ? $this->studentBrief($student) + ['class' => $this->currentClass($student)] : null,
            'invoices' => $student ? $this->payments->outstanding($student)->load(['term:id,name', 'academicYear:id,name', 'schoolClass:id,name', 'stream:id,name'])
                ->map(fn (FeeInvoice $i) => $this->invoiceRow($i->setRelation('student', $student)))->values()->all() : [],
            'methods' => $this->methods->options(),
            'preselect' => (string) $request->query('invoice', ''),
            'today' => CarbonImmutable::today()->toDateString(),
            'currency' => $this->currency(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $payment = $this->payments->record($request->user(), $request->validate(FeePaymentService::rules()));

        return redirect("/school/finance/payments/{$payment->public_id}")->with('success', "Payment recorded. Receipt {$payment->receipt_number}.");
    }

    public function show(Request $request, FeePayment $payment): Response
    {
        $payment->load(['student', 'method:id,name', 'receiver:id,name', 'reverser:id,name', 'checkout']);
        $user = $request->user();
        $allocations = FeePaymentAllocation::query()->where('fee_payment_id', $payment->getKey())->with('invoice:id,public_id,number,kind,total,amount_paid,status,currency')->orderBy('id')->get();
        $refunds = FeeRefund::query()->where('fee_payment_id', $payment->getKey())->with(['method:id,name', 'recorder:id,name', 'confirmer:id,name', 'canceller:id,name'])->orderBy('id')->get();
        $refundable = $this->payments->refundable($payment);
        $awaiting = $refunds->filter(fn (FeeRefund $r) => $r->status === FeeRefundStatus::AwaitingProvider)
            ->reduce(fn (Money $t, FeeRefund $r) => $t->plus(Money::of((string) $r->amount, $payment->currency)), Money::zero($payment->currency));
        $mayRefund = $user->hasPermissionTo(Permission::FinancePaymentsRefund->value);
        $sale = $payment->source === FeePaymentSource::Sale ? InventorySale::query()->where('fee_payment_id', $payment->getKey())->first(['public_id', 'reference']) : null;
        $active = in_array($payment->status, [FeePaymentStatus::Confirmed, FeePaymentStatus::PartiallyRefunded], true);

        return Inertia::render('school/finance/payments/show', [
            'payment' => $this->row($payment) + [
                'payer' => $payment->payer_name,
                'notes' => $payment->notes,
                'refundable' => $refundable->amount(),
                'awaitingProvider' => $awaiting->amount(),
                'reversedAt' => $payment->reversed_at?->toIso8601String(),
                'reversedBy' => $payment->reverser?->name,
                'reversalReason' => $payment->reversal_reason,
                'recordedAt' => $payment->created_at?->toIso8601String(),
                'checkout' => $payment->checkout ? ['id' => $payment->checkout->public_id, 'reference' => $payment->checkout->reference, 'provider' => $payment->checkout->provider, 'providerName' => ucfirst((string) $payment->checkout->provider)] : null,
                'sale' => $sale ? ['id' => $sale->public_id, 'reference' => $sale->reference] : null,
                'allocations' => $allocations->map(fn (FeePaymentAllocation $a) => [
                    'invoice' => $a->invoice ? ['id' => $a->invoice->public_id, 'number' => $a->invoice->number, 'kind' => $a->invoice->kind->label()] : null,
                    'amount' => (string) $a->amount,
                    'refunded' => (string) $a->refunded_amount,
                    'reversed' => $a->reversed_at !== null,
                ])->all(),
                'refunds' => $refunds->map(fn (FeeRefund $r) => [
                    'id' => $r->public_id, 'reference' => $r->reference, 'amount' => (string) $r->amount, 'date' => $r->refunded_on?->toDateString(),
                    'status' => $r->status->value, 'statusLabel' => $r->status->label(), 'channel' => $r->channel->value, 'channelLabel' => $r->channel->label(),
                    'method' => $r->channel === FeeRefundChannel::Provider ? null : $r->method?->name, 'transactionReference' => $r->transaction_reference,
                    'externalReference' => $r->external_reference, 'reason' => $r->reason, 'by' => $r->recorder?->name, 'recordedAt' => $r->created_at?->toIso8601String(),
                    'confirmedBy' => $r->confirmer?->name, 'confirmedAt' => $r->confirmed_at?->toIso8601String(), 'confirmationNote' => $r->confirmation_note,
                    'cancelledBy' => $r->canceller?->name, 'cancelledAt' => $r->cancelled_at?->toIso8601String(), 'cancellationReason' => $r->cancellation_reason,
                ])->all(),
            ],
            'can' => [
                'reverse' => $active && $payment->source === FeePaymentSource::Counter && $user->hasPermissionTo(Permission::FinancePaymentsReverse->value),
                'refund' => $active && $payment->source !== FeePaymentSource::Sale && $refundable->isPositive() && $mayRefund,
                'refundThroughProvider' => $active && $payment->source === FeePaymentSource::Online && $refundable->isPositive() && $mayRefund,
                'confirmRefunds' => $active && $mayRefund,
            ],
            'methods' => $this->methods->options(),
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    public function reverse(Request $request, FeePayment $payment): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $this->payments->reverse($request->user(), $payment, $data['reason']);

        return back()->with('success', "Payment {$payment->receipt_number} reversed. The invoices it paid are due again.");
    }

    public function refund(Request $request, FeePayment $payment): RedirectResponse
    {
        $refund = $this->payments->refund($request->user(), $payment, $request->validate(FeePaymentService::refundRules()));

        return back()->with('success', $refund->status === FeeRefundStatus::AwaitingProvider
            ? "Refund {$refund->reference} recorded as awaiting the provider. Make the refund in the provider's dashboard, then confirm it here with the provider's reference."
            : "Refund {$refund->reference} recorded.");
    }

    /** Phase 11.1: confirms that the provider has returned the money of a refund awaiting it. */
    public function confirmRefund(Request $request, FeePayment $payment, FeeRefund $refund): RedirectResponse
    {
        abort_unless((int) $refund->fee_payment_id === (int) $payment->getKey(), 404);
        $this->payments->confirmRefund($request->user(), $refund, $request->validate(FeePaymentService::confirmRefundRules()));

        return back()->with('success', "Refund {$refund->reference} confirmed as completed by the provider.");
    }

    /** Phase 11.1: cancels a refund that is still awaiting the provider (it was never made). */
    public function cancelRefund(Request $request, FeePayment $payment, FeeRefund $refund): RedirectResponse
    {
        abort_unless((int) $refund->fee_payment_id === (int) $payment->getKey(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $this->payments->cancelRefund($request->user(), $refund, $data['reason']);

        return back()->with('success', "Refund {$refund->reference} cancelled.");
    }

    public function receipt(FeePayment $payment, FinanceDocuments $documents): HttpResponse
    {
        return response($documents->receipt($payment), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$payment->receipt_number.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(FeePayment $p): array
    {
        return [
            'id' => $p->public_id,
            'receipt' => $p->receipt_number,
            'student' => $this->studentBrief($p->student),
            'amount' => (string) $p->amount,
            'refunded' => (string) $p->refunded_amount,
            'currency' => $p->currency,
            'date' => $p->payment_date->toDateString(),
            'method' => $p->method?->name ?? $p->method_type->label(),
            'methodType' => $p->method_type->value,
            'reference' => $p->transaction_reference,
            'source' => $p->source->value,
            'sourceLabel' => $p->source->label(),
            'status' => $p->status->value,
            'receivedBy' => $p->receiver?->name,
        ];
    }
}
