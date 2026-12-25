<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Finance\ExpenseStatus;
use App\Enums\Inventory\PurchaseStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Finance\Expense;
use App\Models\Finance\Supplier;
use App\Models\Inventory\InventoryPurchase;
use App\Services\Finance\SupplierService;
use App\Support\Money;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Suppliers and vendors, shared by inventory purchases and expenses. Viewing needs inventory.view or
 * finance.expenses.view; adding and editing needs inventory.manage or finance.expenses.manage. Suppliers are
 * deactivated, never deleted, so purchase and expense history keeps them.
 */
class SupplierController extends Controller
{
    use PresentsFinance;

    public function __construct(private readonly SupplierService $suppliers) {}

    public function index(Request $request): Response
    {
        abort_unless(SupplierService::canView($request->user()), 403);
        [$filters, $values] = $this->filters($request, [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(RecordStatus::values())],
            'page' => ['nullable', 'integer'],
        ]);
        $like = ($filters['search'] ?? null) ? '%'.addcslashes($filters['search'], '%_\\').'%' : null;

        $suppliers = Supplier::query()->withCount(['purchases', 'expenses'])
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('contact_person', 'like', $like)->orWhere('phone', 'like', $like)))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderBy('name')->paginate(25)->withQueryString();

        return Inertia::render('school/finance/suppliers/index', [
            'suppliers' => PaginatedProps::from($suppliers, fn (Supplier $s) => $this->row($s) + ['purchases' => $s->purchases_count, 'expenses' => $s->expenses_count]),
            'filters' => $values,
            'statuses' => RecordStatus::options(),
            'canManage' => SupplierService::canManage($request->user()),
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless(SupplierService::canManage($request->user()), 403);

        return Inertia::render('school/finance/suppliers/create', ['statuses' => RecordStatus::options()]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(SupplierService::canManage($request->user()), 403);
        $supplier = $this->suppliers->save($request->user(), $request->validate($this->suppliers->rules()));

        return redirect("/school/suppliers/{$supplier->public_id}")->with('success', "{$supplier->name} added.");
    }

    public function show(Request $request, Supplier $supplier): Response
    {
        $user = $request->user();
        abort_unless(SupplierService::canView($user), 403);
        $currency = $this->currency();

        return Inertia::render('school/finance/suppliers/show', [
            'supplier' => $this->row($supplier) + ['address' => $supplier->address, 'notes' => $supplier->notes],
            'purchases' => $user->hasPermissionTo(Permission::InventoryView->value)
                ? InventoryPurchase::query()->where('supplier_id', $supplier->getKey())->latest('purchase_date')->limit(50)->get()
                    ->map(fn (InventoryPurchase $p) => ['id' => $p->public_id, 'reference' => $p->reference, 'date' => $p->purchase_date->toDateString(), 'total' => (string) $p->total_cost, 'status' => $p->status->value])->all()
                : null,
            'expenses' => $user->hasPermissionTo(Permission::FinanceExpensesView->value)
                ? Expense::query()->where('supplier_id', $supplier->getKey())->latest('expense_date')->limit(50)->get()
                    ->map(fn (Expense $e) => ['id' => $e->public_id, 'reference' => $e->reference, 'date' => $e->expense_date->toDateString(), 'description' => $e->description, 'amount' => (string) $e->amount, 'status' => $e->status->value])->all()
                : null,
            'totals' => [
                'received' => Money::of((string) (InventoryPurchase::query()->where('supplier_id', $supplier->getKey())->where('status', PurchaseStatus::Received->value)->sum('total_cost') ?: '0'), $currency)->amount(),
                'approvedExpenses' => Money::of((string) (Expense::query()->where('supplier_id', $supplier->getKey())->where('status', ExpenseStatus::Approved->value)->sum('amount') ?: '0'), $currency)->amount(),
            ],
            'canManage' => SupplierService::canManage($user),
            'currency' => $currency,
        ]);
    }

    public function edit(Request $request, Supplier $supplier): Response
    {
        abort_unless(SupplierService::canManage($request->user()), 403);

        return Inertia::render('school/finance/suppliers/edit', [
            'supplier' => ['id' => $supplier->public_id, 'name' => $supplier->name, 'form' => [
                'name' => $supplier->name, 'contact_person' => $supplier->contact_person ?? '', 'phone' => $supplier->phone ?? '', 'email' => $supplier->email ?? '',
                'address' => $supplier->address ?? '', 'notes' => $supplier->notes ?? '', 'status' => $supplier->status->value,
            ]],
            'statuses' => RecordStatus::options(),
        ]);
    }

    public function update(Request $request, Supplier $supplier): RedirectResponse
    {
        abort_unless(SupplierService::canManage($request->user()), 403);
        $this->suppliers->save($request->user(), $request->validate($this->suppliers->rules($supplier)), $supplier);

        return redirect("/school/suppliers/{$supplier->public_id}")->with('success', 'Supplier saved.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Supplier $s): array
    {
        return [
            'id' => $s->public_id, 'name' => $s->name, 'contactPerson' => $s->contact_person, 'phone' => $s->phone, 'email' => $s->email, 'status' => $s->status->value,
        ];
    }
}
