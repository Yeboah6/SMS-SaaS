<?php

namespace App\Http\Controllers\School\Inventory;

use App\Enums\Inventory\SaleStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventorySale;
use App\Models\Inventory\InventorySaleItem;
use App\Models\People\Student;
use App\Services\Finance\FinanceDocuments;
use App\Services\Finance\FinanceSettings;
use App\Services\Finance\PaymentMethodService;
use App\Services\Inventory\SaleService;
use App\Support\PaginatedProps;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Sales of books and supplies to students. Prices come from the items, stock is checked and taken under a lock, and
 * every sale lands on the student's account (paid at once, or on credit where the school allows it).
 */
class SaleController extends Controller
{
    use PresentsFinance;

    public function __construct(private readonly SaleService $sales) {}

    public function index(Request $request): Response
    {
        [$filters, $values] = $this->filters($request, [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(SaleStatus::values())],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer'],
        ]);
        $like = ($filters['search'] ?? null) ? '%'.addcslashes($filters['search'], '%_\\').'%' : null;

        $sales = InventorySale::query()->with(['student:id,public_id,first_name,middle_name,last_name,admission_number,status', 'seller:id,name', 'invoice:id,total,amount_paid,status,currency'])
            ->withSum('items as units', 'quantity')
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('reference', 'like', $like)
                ->orWhereHas('student', fn ($s) => $s->where('admission_number', 'like', $like)->orWhere('first_name', 'like', $like)->orWhere('last_name', 'like', $like))))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('sale_date', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('sale_date', '<=', $d))
            ->orderByDesc('sale_date')->orderByDesc('id')->paginate(25)->withQueryString();

        return Inertia::render('school/inventory/sales/index', [
            'sales' => PaginatedProps::from($sales, fn (InventorySale $s) => $this->row($s)),
            'filters' => $values,
            'statuses' => SaleStatus::options(),
            'currency' => $this->currency(),
        ]);
    }

    public function create(Request $request, PaymentMethodService $methods, FinanceSettings $settings): Response
    {
        $student = $request->filled('student') ? Student::query()->where('public_id', (string) $request->query('student'))->first() : null;

        return Inertia::render('school/inventory/sales/create', [
            'student' => $student ? $this->studentBrief($student) + ['class' => $this->currentClass($student)] : null,
            'items' => InventoryItem::query()->where('status', RecordStatus::Active->value)->orderBy('name')
                ->get(['public_id', 'name', 'sku', 'unit', 'selling_price', 'quantity_on_hand'])
                ->map(fn (InventoryItem $i) => ['value' => $i->public_id, 'label' => "{$i->name} ({$i->sku})", 'unit' => $i->unit, 'price' => (string) $i->selling_price, 'quantity' => (int) $i->quantity_on_hand])->all(),
            'methods' => $methods->options(),
            'allowCredit' => $settings->policy()['allow_credit_sales'],
            'canDiscount' => $request->user()->hasPermissionTo(Permission::FinanceDiscountsManage->value),
            'preselect' => (string) $request->query('item', ''),
            'today' => CarbonImmutable::today()->toDateString(),
            'currency' => $this->currency(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $sale = $this->sales->sell($request->user(), $request->validate(SaleService::rules()));

        return redirect("/school/inventory/sales/{$sale->public_id}")->with('success', "Sale {$sale->reference} completed.");
    }

    public function show(Request $request, InventorySale $sale): Response
    {
        $sale->load(['student', 'seller:id,name', 'voider:id,name', 'invoice', 'payment:id,public_id,receipt_number,status,method_type,school_payment_method_id', 'payment.method:id,name']);
        $sale->loadSum('items as units', 'quantity');
        $user = $request->user();

        return Inertia::render('school/inventory/sales/show', [
            'sale' => $this->row($sale) + [
                'notes' => $sale->notes,
                'invoice' => $sale->invoice ? ['id' => $sale->invoice->public_id, 'number' => $sale->invoice->number, 'status' => $sale->invoice->displayStatus()] : null,
                'payment' => $sale->payment ? ['id' => $sale->payment->public_id, 'receipt' => $sale->payment->receipt_number, 'status' => $sale->payment->status->value, 'method' => $sale->payment->method?->name] : null,
                'voidedBy' => $sale->voider?->name,
                'voidedAt' => $sale->voided_at?->toIso8601String(),
                'voidReason' => $sale->void_reason,
                'lines' => InventorySaleItem::query()->where('inventory_sale_id', $sale->getKey())->with('item:id,public_id,name,sku,unit')->orderBy('id')->get()
                    ->map(fn (InventorySaleItem $l) => [
                        'item' => $l->item ? ['id' => $l->item->public_id, 'name' => $l->item->name, 'sku' => $l->item->sku, 'unit' => $l->item->unit] : null,
                        'quantity' => (int) $l->quantity, 'unitPrice' => (string) $l->unit_price, 'total' => (string) $l->line_total,
                    ])->all(),
            ],
            'can' => [
                'void' => $sale->status === SaleStatus::Completed && $user->hasPermissionTo(Permission::InventorySalesManage->value)
                    && ($sale->fee_payment_id === null || $user->hasPermissionTo(Permission::FinancePaymentsReverse->value)),
                'pay' => $sale->status === SaleStatus::Completed && $sale->invoice?->status->isOpen() && $user->hasPermissionTo(Permission::FinancePaymentsRecord->value),
            ],
        ]);
    }

    public function void(Request $request, InventorySale $sale): RedirectResponse
    {
        $this->sales->void($request->user(), $sale, $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason']);

        return back()->with('success', "Sale {$sale->reference} voided. The stock is back and the student's account has been corrected.");
    }

    public function receipt(InventorySale $sale, FinanceDocuments $documents): HttpResponse
    {
        return response($documents->saleReceipt($sale), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$sale->reference.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(InventorySale $s): array
    {
        return [
            'id' => $s->public_id,
            'reference' => $s->reference,
            'student' => $this->studentBrief($s->student),
            'date' => $s->sale_date->toDateString(),
            'units' => (int) ($s->getAttributes()['units'] ?? 0),
            'subtotal' => (string) $s->subtotal,
            'discount' => (string) $s->discount_amount,
            'total' => (string) $s->total,
            'paid' => (string) ($s->invoice?->amount_paid ?? '0.00'),
            'balance' => $s->status === SaleStatus::Completed && $s->invoice?->status->isOpen() ? $s->invoice->balance()->amount() : '0.00',
            'currency' => $s->currency,
            'status' => $s->status->value,
            'soldBy' => $s->seller?->name,
        ];
    }
}
