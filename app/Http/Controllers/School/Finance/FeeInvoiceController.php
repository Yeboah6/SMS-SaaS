<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Finance\FeeInvoiceKind;
use App\Enums\Finance\FeeInvoiceStatus;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Academic\AcademicTerm;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeeInvoiceItem;
use App\Models\Finance\FeePaymentAllocation;
use App\Models\Inventory\InventorySale;
use App\Models\People\Student;
use App\Services\Finance\FeeInvoiceService;
use App\Services\Finance\FinanceDocuments;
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
 * School-fee invoices: generated in bulk from the active fee structures (one invoice per student, each fee billed
 * once per period), extra charges entered by hand, and sale invoices created by inventory sales. Invoices with money
 * on them are never cancelled; nothing is deleted.
 */
class FeeInvoiceController extends Controller
{
    use PresentsFinance;

    public function __construct(private readonly FeeInvoiceService $invoices) {}

    public function index(Request $request): Response
    {
        [$filters, $values] = $this->filters($request, [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([...FeeInvoiceStatus::values(), 'overdue'])],
            'kind' => ['nullable', Rule::in(FeeInvoiceKind::values())],
            'term' => ['nullable', 'integer'],
            'class' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer'],
        ]);
        $search = $filters['search'] ?? null;
        $like = $search ? '%'.addcslashes($search, '%_\\').'%' : null;

        $invoices = FeeInvoice::query()->with(['student:id,public_id,first_name,middle_name,last_name,admission_number,status', 'schoolClass:id,name', 'stream:id,name', 'term:id,name', 'academicYear:id,name'])
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', $like)->orWhereHas('student', fn ($s) => $s
                ->where('admission_number', 'like', $like)->orWhere('first_name', 'like', $like)->orWhere('last_name', 'like', $like))))
            ->when($filters['status'] ?? null, fn ($q, $s) => $s === 'overdue' ? $q->overdue() : $q->where('status', $s))
            ->when($filters['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->when($filters['term'] ?? null, fn ($q, $id) => $q->where('academic_term_id', $id))
            ->when($filters['class'] ?? null, fn ($q, $id) => $q->where('school_class_id', $id))
            ->orderByDesc('issue_date')->orderByDesc('id')->paginate(25)->withQueryString();

        return Inertia::render('school/finance/invoices/index', [
            'invoices' => PaginatedProps::from($invoices, fn (FeeInvoice $i) => $this->invoiceRow($i)),
            'filters' => $values,
            'options' => [
                'statuses' => [...array_map(fn (FeeInvoiceStatus $s) => ['value' => $s->value, 'label' => $s->label()], FeeInvoiceStatus::cases()), ['value' => 'overdue', 'label' => 'Overdue']],
                'kinds' => FeeInvoiceKind::options(),
                'terms' => $this->termOptions(),
                'classes' => $this->classOptions(),
            ],
        ]);
    }

    public function show(Request $request, FeeInvoice $invoice): Response
    {
        $invoice->load(['student', 'schoolClass:id,name', 'stream:id,name', 'term:id,name', 'academicYear:id,name', 'items', 'issuer:id,name', 'canceller:id,name']);
        $user = $request->user();
        $allocations = FeePaymentAllocation::query()->where('fee_invoice_id', $invoice->getKey())->with('payment.method:id,name')->orderBy('id')->get();
        $sale = $invoice->kind === FeeInvoiceKind::Sale ? InventorySale::query()->where('fee_invoice_id', $invoice->getKey())->first(['public_id', 'reference']) : null;
        $manage = $user->hasPermissionTo(Permission::FinanceInvoicesManage->value);

        return Inertia::render('school/finance/invoices/show', [
            'invoice' => $this->invoiceRow($invoice) + [
                'subtotal' => (string) $invoice->subtotal,
                'reductions' => (string) $invoice->reductions_total,
                'notes' => $invoice->notes,
                'issuedBy' => $invoice->issuer?->name,
                'paidAt' => $invoice->paid_at?->toIso8601String(),
                'cancelledAt' => $invoice->cancelled_at?->toIso8601String(),
                'cancelledBy' => $invoice->canceller?->name,
                'cancellationReason' => $invoice->cancellation_reason,
                'overdue' => $invoice->isOverdue(),
                'sale' => $sale ? ['id' => $sale->public_id, 'reference' => $sale->reference] : null,
                'items' => $invoice->items->sortBy('id')->values()->map(fn (FeeInvoiceItem $item) => [
                    'id' => $item->getKey(),
                    'kind' => $item->kind->value,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unitAmount' => (string) $item->unit_amount,
                    'amount' => (string) $item->amount,
                    'optional' => $item->is_mandatory === false && ! $item->kind->isReduction(),
                    'reduction' => $item->kind->isReduction(),
                ])->all(),
                'payments' => $allocations->map(fn (FeePaymentAllocation $a) => [
                    'id' => $a->payment?->public_id,
                    'receipt' => $a->payment?->receipt_number,
                    'date' => $a->payment?->payment_date?->toDateString(),
                    'method' => $a->payment?->method?->name,
                    'amount' => (string) $a->amount,
                    'refunded' => (string) $a->refunded_amount,
                    'status' => $a->payment?->status->value,
                    'reversed' => $a->payment?->status === FeePaymentStatus::Reversed,
                ])->all(),
            ],
            'can' => [
                'manage' => $manage && $invoice->status->isOpen(),
                'cancel' => $manage && $invoice->status->isOpen() && $invoice->kind !== FeeInvoiceKind::Sale && Money::of((string) $invoice->amount_paid, $invoice->currency)->isZero(),
                'pay' => $user->hasPermissionTo(Permission::FinancePaymentsRecord->value) && $invoice->status->isOpen(),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        $student = $request->filled('student') ? Student::query()->where('public_id', (string) $request->query('student'))->first() : null;

        return Inertia::render('school/finance/invoices/create', [
            'student' => $student ? $this->studentBrief($student) + ['class' => $this->currentClass($student)] : null,
            'options' => ['terms' => $this->termOptions(), 'categories' => $this->feeCategoryOptions()],
            'defaults' => ['issueDate' => CarbonImmutable::today()->toDateString(), 'term' => (string) ($this->currentTerm()?->getKey() ?? '')],
            'currency' => $this->currency(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $invoice = $this->invoices->createAdditional($request->user(), $request->validate(FeeInvoiceService::additionalRules()));

        return redirect("/school/finance/invoices/{$invoice->public_id}")->with('success', "Invoice {$invoice->number} issued.");
    }

    /** The bulk generation form, with a preview of what would be billed when a term is chosen. Nothing is written. */
    public function generate(Request $request): Response
    {
        $params = $request->validate([
            'academic_term_id' => ['nullable', 'integer'],
            'class_ids' => ['array'], 'class_ids.*' => ['integer'],
            'stream_ids' => ['array'], 'stream_ids.*' => ['integer'],
            'issue_date' => ['nullable', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $term = empty($params['academic_term_id']) ? $this->currentTerm() : AcademicTerm::query()->find($params['academic_term_id']);
        $issueDate = $params['issue_date'] ?? CarbonImmutable::today()->toDateString();
        $preview = null;

        if (! empty($params['academic_term_id']) && $term !== null) {
            $plan = $this->invoices->preview($request->user(), ['academic_term_id' => $term->getKey(), 'issue_date' => $issueDate] + $params);
            $preview = [
                'count' => $plan['bills']->count(),
                'skipped' => $plan['skipped'],
                'total' => $plan['bills']->reduce(fn ($sum, $bill) => $sum->plus(Money::of($bill['total'], $this->currency())), Money::zero($this->currency()))->amount(),
                'bills' => $plan['bills']->take(200)->map(fn (array $bill) => [
                    'student' => $this->studentBrief($bill['enrolment']->student),
                    'class' => trim(($bill['enrolment']->schoolClass?->name ?? '').' '.($bill['enrolment']->stream?->name ?? '')),
                    'lines' => collect($bill['items'])->map(fn ($item) => ['description' => $item['description'], 'amount' => $item['amount']->amount(), 'optional' => ! $item['is_mandatory'],
                        'reductions' => collect($item['reductions'])->map(fn ($r) => ['description' => $r['description'], 'amount' => $r['amount']->amount()])->all()])->all(),
                    'subtotal' => $bill['subtotal'],
                    'reductions' => $bill['reductions'],
                    'total' => $bill['total'],
                    'dueDate' => $bill['due_date'],
                ])->values()->all(),
            ];
        }

        return Inertia::render('school/finance/invoices/generate', [
            'form' => [
                'academic_term_id' => $term ? (string) $term->getKey() : '',
                'class_ids' => array_map('strval', $params['class_ids'] ?? []),
                'stream_ids' => array_map('strval', $params['stream_ids'] ?? []),
                'issue_date' => $issueDate,
                'due_date' => $params['due_date'] ?? '',
            ],
            'preview' => $preview,
            'options' => ['terms' => $this->termOptions(), 'classes' => $this->classOptions()],
            'currency' => $this->currency(),
        ]);
    }

    public function storeGenerated(Request $request): RedirectResponse
    {
        $result = $this->invoices->generate($request->user(), $request->validate(FeeInvoiceService::generationRules()));
        $created = $result['created']->count();

        return redirect('/school/finance/invoices?term='.$request->integer('academic_term_id'))
            ->with('success', $created === 0 ? 'No new invoices: every eligible student is already billed for these fees.'
                : "{$created} invoice".($created === 1 ? '' : 's').' issued'.($result['skipped'] > 0 ? ", {$result['skipped']} already billed" : '').'.');
    }

    public function edit(FeeInvoice $invoice): Response
    {
        abort_unless($invoice->status->isOpen(), 404);
        $invoice->load(['student', 'term:id,name', 'academicYear:id,name', 'schoolClass:id,name', 'stream:id,name']);

        return Inertia::render('school/finance/invoices/edit', [
            'invoice' => $this->invoiceRow($invoice) + ['notes' => $invoice->notes ?? ''],
        ]);
    }

    public function update(Request $request, FeeInvoice $invoice): RedirectResponse
    {
        $this->invoices->updateDetails($request->user(), $invoice, $request->validate([
            'due_date' => ['required', 'date_format:Y-m-d'],
            'notes' => [$invoice->kind === FeeInvoiceKind::Additional ? 'required' : 'nullable', 'string', 'max:500'],
        ]));

        return redirect("/school/finance/invoices/{$invoice->public_id}")->with('success', 'Invoice updated.');
    }

    public function cancel(Request $request, FeeInvoice $invoice): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $this->invoices->cancel($request->user(), $invoice, $data['reason']);

        return back()->with('success', "Invoice {$invoice->number} cancelled.");
    }

    public function pdf(FeeInvoice $invoice, FinanceDocuments $documents): HttpResponse
    {
        return response($documents->invoice($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$invoice->number.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
