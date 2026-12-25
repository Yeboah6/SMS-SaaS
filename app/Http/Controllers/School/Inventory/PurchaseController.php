<?php

namespace App\Http\Controllers\School\Inventory;

use App\Enums\Inventory\PurchaseStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Http\Controllers\School\Finance\ExpenseController;
use App\Models\Finance\FinanceAttachment;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryPurchase;
use App\Models\Inventory\InventoryPurchaseItem;
use App\Services\Finance\FinanceAttachmentService;
use App\Services\Finance\PaymentMethodService;
use App\Services\Inventory\PurchaseService;
use App\Support\PaginatedProps;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Stock purchases from suppliers. A purchase is a draft until the goods arrive; receiving it adds the stock (one
 * ledger movement per line, re-averaging the cost) and can record the purchase as an expense. Received purchases
 * cannot be changed; drafts can be cancelled with a reason.
 */
class PurchaseController extends Controller
{
    use PresentsFinance;

    public function __construct(private readonly PurchaseService $purchases) {}

    public function index(Request $request): Response
    {
        [$filters, $values] = $this->filters($request, [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(PurchaseStatus::values())],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer'],
        ]);
        $like = ($filters['search'] ?? null) ? '%'.addcslashes($filters['search'], '%_\\').'%' : null;

        $purchases = InventoryPurchase::query()->with(['supplier:id,name', 'recorder:id,name'])->withSum('items as units', 'quantity')
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('reference', 'like', $like)->orWhere('supplier_invoice_number', 'like', $like)
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', $like))))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('purchase_date', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('purchase_date', '<=', $d))
            ->orderByDesc('purchase_date')->orderByDesc('id')->paginate(25)->withQueryString();

        return Inertia::render('school/inventory/purchases/index', [
            'purchases' => PaginatedProps::from($purchases, fn (InventoryPurchase $p) => $this->row($p)),
            'filters' => $values,
            'statuses' => PurchaseStatus::options(),
            'currency' => $this->currency(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('school/inventory/purchases/create', [
            'options' => $this->formOptions(),
            'today' => CarbonImmutable::today()->toDateString(),
            'currency' => $this->currency(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $purchase = $this->purchases->create($request->user(), $request->validate(PurchaseService::rules()));

        return redirect("/school/inventory/purchases/{$purchase->public_id}")->with('success', "Purchase {$purchase->reference} saved as a draft. Receive it when the goods arrive.");
    }

    public function show(Request $request, InventoryPurchase $purchase, PaymentMethodService $methods): Response
    {
        $purchase->load(['supplier:id,public_id,name', 'recorder:id,name', 'receiver:id,name', 'canceller:id,name', 'expense:id,public_id,reference,status', 'attachments.uploader:id,name']);
        $purchase->loadSum('items as units', 'quantity');
        $user = $request->user();
        $draft = $purchase->status === PurchaseStatus::Draft;
        $manage = $user->hasPermissionTo(Permission::InventoryPurchasesManage->value);
        $expenses = $user->hasPermissionTo(Permission::FinanceExpensesManage->value);

        return Inertia::render('school/inventory/purchases/show', [
            'purchase' => $this->row($purchase) + [
                'supplier' => $purchase->supplier ? ['id' => $purchase->supplier->public_id, 'name' => $purchase->supplier->name] : null,
                'notes' => $purchase->notes,
                'receivedBy' => $purchase->receiver?->name,
                'receivedAt' => $purchase->received_at?->toIso8601String(),
                'cancelledBy' => $purchase->canceller?->name,
                'cancelledAt' => $purchase->cancelled_at?->toIso8601String(),
                'cancellationReason' => $purchase->cancellation_reason,
                'expense' => $purchase->expense ? ['id' => $purchase->expense->public_id, 'reference' => $purchase->expense->reference, 'status' => $purchase->expense->status->value] : null,
                'lines' => InventoryPurchaseItem::query()->where('inventory_purchase_id', $purchase->getKey())->with('item:id,public_id,name,sku,unit')->orderBy('id')->get()
                    ->map(fn (InventoryPurchaseItem $l) => [
                        'item' => $l->item ? ['id' => $l->item->public_id, 'name' => $l->item->name, 'sku' => $l->item->sku, 'unit' => $l->item->unit] : null,
                        'quantity' => (int) $l->quantity, 'unitCost' => (string) $l->unit_cost, 'total' => (string) $l->line_total,
                    ])->all(),
                'attachments' => $purchase->attachments->map(fn (FinanceAttachment $a) => ExpenseController::attachmentRow($a))->all(),
            ],
            'can' => [
                'edit' => $draft && $manage,
                'receive' => $draft && $manage,
                'cancel' => $draft && $manage,
                'recordExpense' => $expenses,
                'attach' => $purchase->status !== PurchaseStatus::Cancelled && $manage,
            ],
            'expenseOptions' => $expenses && $draft ? ['categories' => $this->expenseCategoryOptions(), 'methods' => $methods->options()] : null,
        ]);
    }

    public function edit(InventoryPurchase $purchase): Response
    {
        abort_unless($purchase->status === PurchaseStatus::Draft, 404);
        $purchase->load('supplier:id,public_id');

        return Inertia::render('school/inventory/purchases/edit', [
            'purchase' => ['id' => $purchase->public_id, 'reference' => $purchase->reference, 'form' => [
                'supplier_id' => $purchase->supplier?->public_id ?? '',
                'purchase_date' => $purchase->purchase_date->toDateString(),
                'supplier_invoice_number' => $purchase->supplier_invoice_number ?? '',
                'notes' => $purchase->notes ?? '',
                'items' => InventoryPurchaseItem::query()->where('inventory_purchase_id', $purchase->getKey())->with('item:id,public_id')->orderBy('id')->get()
                    ->map(fn (InventoryPurchaseItem $l) => ['inventory_item_id' => $l->item?->public_id ?? '', 'quantity' => (string) $l->quantity, 'unit_cost' => (string) $l->unit_cost])->all(),
            ]],
            'options' => $this->formOptions(),
            'today' => CarbonImmutable::today()->toDateString(),
            'currency' => $this->currency(),
        ]);
    }

    public function update(Request $request, InventoryPurchase $purchase): RedirectResponse
    {
        $this->purchases->update($request->user(), $purchase, $request->validate(PurchaseService::rules()));

        return redirect("/school/inventory/purchases/{$purchase->public_id}")->with('success', 'Purchase saved.');
    }

    public function receive(Request $request, InventoryPurchase $purchase): RedirectResponse
    {
        $options = $request->validate([
            'record_expense' => ['boolean'],
            'expense_category_id' => ['nullable', 'integer', 'required_if_accepted:record_expense'],
            'school_payment_method_id' => ['nullable', 'integer'],
        ]);
        $this->purchases->receive($request->user(), $purchase, $options);

        return back()->with('success', "Purchase {$purchase->reference} received. The stock has been added.");
    }

    public function cancel(Request $request, InventoryPurchase $purchase): RedirectResponse
    {
        $this->purchases->cancel($request->user(), $purchase, $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason']);

        return back()->with('success', "Purchase {$purchase->reference} cancelled.");
    }

    public function attach(Request $request, InventoryPurchase $purchase, FinanceAttachmentService $attachments): RedirectResponse
    {
        $data = $request->validate(FinanceAttachmentService::rules());
        $attachments->upload($request->user(), $purchase, $data['title'], $request->file('file'));

        return back()->with('success', 'Document added.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(InventoryPurchase $p): array
    {
        return [
            'id' => $p->public_id,
            'reference' => $p->reference,
            'supplierName' => $p->supplier?->name,
            'date' => $p->purchase_date->toDateString(),
            'supplierInvoice' => $p->supplier_invoice_number,
            'units' => (int) ($p->getAttributes()['units'] ?? 0),
            'total' => (string) $p->total_cost,
            'currency' => $p->currency,
            'status' => $p->status->value,
            'recordedBy' => $p->recorder?->name,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'suppliers' => $this->supplierOptions(),
            'items' => InventoryItem::query()->where('status', RecordStatus::Active->value)->orderBy('name')->get(['public_id', 'name', 'sku', 'unit', 'purchase_price'])
                ->map(fn (InventoryItem $i) => ['value' => $i->public_id, 'label' => "{$i->name} ({$i->sku})", 'unit' => $i->unit, 'cost' => (string) $i->purchase_price])->all(),
        ];
    }
}
