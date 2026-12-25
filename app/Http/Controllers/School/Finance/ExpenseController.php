<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Finance\ExpenseStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Finance\Expense;
use App\Models\Finance\ExpenseCategory;
use App\Models\Finance\FinanceAttachment;
use App\Models\Inventory\InventoryPurchase;
use App\Services\Finance\ExpenseService;
use App\Services\Finance\FinanceAttachmentService;
use App\Services\Finance\PaymentMethodService;
use App\Support\Money;
use App\Support\PaginatedProps;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * School expenses with their supporting documents. An expense counts in reports once approved; approval comes from
 * someone holding finance.expenses.approve other than the person who recorded it. Approved expenses are voided with a
 * reason, never edited or deleted.
 */
class ExpenseController extends Controller
{
    use PresentsFinance;

    public function __construct(private readonly ExpenseService $expenses, private readonly PaymentMethodService $methods) {}

    public function index(Request $request): Response
    {
        [$filters, $values] = $this->filters($request, [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(ExpenseStatus::values())],
            'category' => ['nullable', 'integer'],
            'term' => ['nullable', 'integer'],
            'year' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer'],
        ]);
        $like = ($filters['search'] ?? null) ? '%'.addcslashes($filters['search'], '%_\\').'%' : null;
        $query = Expense::query()
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('reference', 'like', $like)->orWhere('description', 'like', $like)->orWhere('payee', 'like', $like)))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['category'] ?? null, fn ($q, $id) => $q->where('expense_category_id', $id))
            ->when($filters['term'] ?? null, fn ($q, $id) => $q->where('academic_term_id', $id))
            ->when($filters['year'] ?? null, fn ($q, $id) => $q->where('academic_year_id', $id))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('expense_date', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('expense_date', '<=', $d));
        $approvedTotal = (clone $query)->where('status', ExpenseStatus::Approved->value)->sum('amount');
        $expenses = $query->with(['category:id,name', 'recorder:id,name'])->orderByDesc('expense_date')->orderByDesc('id')->paginate(25)->withQueryString();

        return Inertia::render('school/finance/expenses/index', [
            'expenses' => PaginatedProps::from($expenses, fn (Expense $e) => $this->row($e)),
            'approvedTotal' => Money::of(is_numeric($approvedTotal) ? (string) $approvedTotal : '0', $this->currency())->amount(),
            'filters' => $values,
            'options' => [
                'statuses' => ExpenseStatus::options(),
                'categories' => $this->expenseCategoryOptions(false),
                'years' => $this->yearOptions(),
            ],
            'currency' => $this->currency(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('school/finance/expenses/create', ['options' => $this->formOptions(), 'today' => CarbonImmutable::today()->toDateString(), 'currency' => $this->currency()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $expense = $this->expenses->create($request->user(), $request->validate(ExpenseService::rules()));

        return redirect("/school/finance/expenses/{$expense->public_id}")->with('success', "Expense {$expense->reference} recorded. It counts once another approver approves it.");
    }

    public function show(Request $request, Expense $expense, FinanceAttachmentService $attachments): Response
    {
        $expense->load(['category:id,name', 'method:id,name', 'supplier:id,public_id,name', 'term:id,name', 'academicYear:id,name', 'recorder:id,name', 'decider:id,name', 'voider:id,name', 'attachments.uploader:id,name']);
        $user = $request->user();
        $approver = $user->hasPermissionTo(Permission::FinanceExpensesApprove->value);
        $purchase = InventoryPurchase::query()->where('expense_id', $expense->getKey())->first(['public_id', 'reference']);
        $pending = $expense->status === ExpenseStatus::Pending;
        $conflict = $pending && $approver ? $this->expenses->conflict($user, $expense) : null;

        return Inertia::render('school/finance/expenses/show', [
            'expense' => $this->row($expense) + [
                'method' => $expense->method?->name,
                'transactionReference' => $expense->transaction_reference,
                'supplier' => $expense->supplier ? ['id' => $expense->supplier->public_id, 'name' => $expense->supplier->name] : null,
                'period' => trim(($expense->term?->name ?? '').' '.($expense->academicYear?->name ?? '')) ?: null,
                'notes' => $expense->notes,
                'decidedBy' => $expense->decider?->name,
                'decidedAt' => $expense->decided_at?->toIso8601String(),
                'decisionNote' => $expense->decision_note,
                'voidedBy' => $expense->voider?->name,
                'voidedAt' => $expense->voided_at?->toIso8601String(),
                'voidReason' => $expense->void_reason,
                'recordedAt' => $expense->created_at?->toIso8601String(),
                'purchase' => $purchase ? ['id' => $purchase->public_id, 'reference' => $purchase->reference] : null,
                'attachments' => $expense->attachments->map(fn (FinanceAttachment $a) => $this->attachmentRow($a))->all(),
            ],
            'can' => [
                'edit' => $expense->status === ExpenseStatus::Pending && $user->hasPermissionTo(Permission::FinanceExpensesManage->value),
                'decide' => $pending && $approver && $conflict === null,
                'void' => $expense->status === ExpenseStatus::Approved && $approver,
                'attach' => $expense->status !== ExpenseStatus::Rejected && $user->hasPermissionTo(Permission::FinanceExpensesManage->value),
            ],
            // Phase 11.1: why this approver cannot decide (they recorded it or changed it), shown on the page.
            'independence' => $conflict,
        ]);
    }

    public function edit(Expense $expense): Response
    {
        abort_unless($expense->status === ExpenseStatus::Pending, 404);
        $expense->load('supplier:id,public_id');

        return Inertia::render('school/finance/expenses/edit', [
            'expense' => [
                'id' => $expense->public_id,
                'reference' => $expense->reference,
                'form' => [
                    'expense_category_id' => (string) $expense->expense_category_id,
                    'description' => $expense->description,
                    'amount' => (string) $expense->amount,
                    'expense_date' => $expense->expense_date->toDateString(),
                    'academic_term_id' => $expense->academic_term_id ? (string) $expense->academic_term_id : '',
                    'school_payment_method_id' => $expense->school_payment_method_id ? (string) $expense->school_payment_method_id : '',
                    'transaction_reference' => $expense->transaction_reference ?? '',
                    'supplier_id' => $expense->supplier?->public_id ?? '',
                    'payee' => $expense->payee ?? '',
                    'notes' => $expense->notes ?? '',
                ],
            ],
            'options' => $this->formOptions(),
            'today' => CarbonImmutable::today()->toDateString(),
            'currency' => $this->currency(),
        ]);
    }

    public function update(Request $request, Expense $expense): RedirectResponse
    {
        $this->expenses->update($request->user(), $expense, $request->validate(ExpenseService::rules()));

        return redirect("/school/finance/expenses/{$expense->public_id}")->with('success', 'Expense saved.');
    }

    public function approve(Request $request, Expense $expense): RedirectResponse
    {
        $this->expenses->approve($request->user(), $expense, $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null);

        return back()->with('success', 'Expense approved.');
    }

    public function reject(Request $request, Expense $expense): RedirectResponse
    {
        $this->expenses->reject($request->user(), $expense, $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']])['note']);

        return back()->with('success', 'Expense rejected.');
    }

    public function void(Request $request, Expense $expense): RedirectResponse
    {
        $this->expenses->void($request->user(), $expense, $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason']);

        return back()->with('success', 'Expense voided. It no longer counts in reports.');
    }

    public function attach(Request $request, Expense $expense, FinanceAttachmentService $attachments): RedirectResponse
    {
        $data = $request->validate(FinanceAttachmentService::rules());
        $attachments->upload($request->user(), $expense, $data['title'], $request->file('file'));

        return back()->with('success', 'Document added.');
    }

    public function download(Request $request, FinanceAttachment $attachment, FinanceAttachmentService $attachments): StreamedResponse
    {
        abort_unless($attachments->canDownload($request->user(), $attachment), 403);

        return $attachments->download($attachment);
    }

    public function categories(): Response
    {
        return Inertia::render('school/finance/expense-categories/index', [
            'categories' => ExpenseCategory::query()->withCount('expenses')->orderBy('name')->get()->map(fn (ExpenseCategory $c) => [
                'id' => $c->getKey(), 'name' => $c->name, 'description' => $c->description, 'status' => $c->status->value, 'expenses' => $c->expenses_count,
            ])->all(),
            'statuses' => RecordStatus::options(),
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $category = $this->expenses->saveCategory($request->user(), $request->validate($this->expenses->categoryRules()));

        return back()->with('success', "{$category->name} added.");
    }

    public function updateCategory(Request $request, ExpenseCategory $category): RedirectResponse
    {
        $this->expenses->saveCategory($request->user(), $request->validate($this->expenses->categoryRules($category)), $category);

        return back()->with('success', 'Expense category saved.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Expense $e): array
    {
        return [
            'id' => $e->public_id,
            'reference' => $e->reference,
            'description' => $e->description,
            'category' => $e->category?->name,
            'amount' => (string) $e->amount,
            'currency' => $e->currency,
            'date' => $e->expense_date->toDateString(),
            'payee' => $e->payee,
            'status' => $e->status->value,
            'recordedBy' => $e->recorder?->name,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function attachmentRow(FinanceAttachment $a): array
    {
        return [
            'id' => $a->public_id,
            'title' => $a->title,
            'name' => $a->original_name,
            'size' => (int) $a->size,
            'uploadedBy' => $a->uploader?->name,
            'uploadedAt' => $a->created_at?->toIso8601String(),
            'url' => "/school/finance/attachments/{$a->public_id}",
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'categories' => $this->expenseCategoryOptions(),
            'methods' => $this->methods->options(),
            'suppliers' => $this->supplierOptions(),
            'terms' => $this->termOptions(),
        ];
    }
}
