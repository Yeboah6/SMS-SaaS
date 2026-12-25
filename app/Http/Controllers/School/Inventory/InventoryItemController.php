<?php

namespace App\Http\Controllers\School\Inventory;

use App\Enums\Inventory\PurchaseStatus;
use App\Enums\Inventory\SaleStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryPurchaseItem;
use App\Models\Inventory\InventorySaleItem;
use App\Models\Inventory\StockMovement;
use App\Services\Inventory\InventoryCatalogueService;
use App\Services\Inventory\InventoryReports;
use App\Services\Tenancy\SchoolStorage;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Inventory categories and items (exercise books, textbooks, stationery…). Quantities are never edited here: they
 * change only through purchases received, sales and stock adjustments, each written to the stock ledger.
 */
class InventoryItemController extends Controller
{
    use PresentsFinance;

    public function __construct(private readonly InventoryCatalogueService $catalogue) {}

    public function index(Request $request): Response
    {
        [$filters, $values] = $this->filters($request, [
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(RecordStatus::values())],
            'stock' => ['nullable', 'in:low,out'],
            'page' => ['nullable', 'integer'],
        ]);
        $like = ($filters['search'] ?? null) ? '%'.addcslashes($filters['search'], '%_\\').'%' : null;

        $items = InventoryItem::query()->with('category:id,name')
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('sku', 'like', $like)))
            ->when($filters['category'] ?? null, fn ($q, $id) => $q->where('inventory_category_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when(($filters['stock'] ?? null) === 'low', fn ($q) => $q->whereRaw('quantity_on_hand <= GREATEST(reorder_level, minimum_stock)')->whereRaw('GREATEST(reorder_level, minimum_stock) > 0'))
            ->when(($filters['stock'] ?? null) === 'out', fn ($q) => $q->where('quantity_on_hand', 0))
            ->orderBy('name')->paginate(25)->withQueryString();

        return Inertia::render('school/inventory/items/index', [
            'items' => PaginatedProps::from($items, fn (InventoryItem $i) => $this->row($i)),
            'filters' => $values,
            'options' => ['categories' => $this->categoryOptions(false), 'statuses' => RecordStatus::options()],
            'lowStock' => InventoryItem::query()->where('status', RecordStatus::Active->value)
                ->whereRaw('quantity_on_hand <= GREATEST(reorder_level, minimum_stock)')->whereRaw('GREATEST(reorder_level, minimum_stock) > 0')->count(),
            'currency' => $this->currency(),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->catalogue->ensureDefaultCategories();

        return Inertia::render('school/inventory/items/create', [
            'options' => $this->formOptions(),
            'canSetOpening' => $request->user()->hasPermissionTo(Permission::InventoryStockAdjust->value),
            'currency' => $this->currency(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $item = $this->catalogue->saveItem($request->user(), $request->validate($this->catalogue->itemRules()));

        return redirect("/school/inventory/items/{$item->public_id}")->with('success', "{$item->name} added.");
    }

    public function show(Request $request, InventoryItem $item, InventoryReports $reports): Response
    {
        $item->load(['category:id,name', 'supplier:id,public_id,name', 'creator:id,name']);
        $user = $request->user();

        return Inertia::render('school/inventory/items/show', [
            'item' => $this->row($item) + [
                'description' => $item->description,
                'purchasePrice' => (string) $item->purchase_price,
                'supplier' => $item->supplier ? ['id' => $item->supplier->public_id, 'name' => $item->supplier->name] : null,
                'value' => (string) InventoryReports::value($item),
                'hasImage' => $item->image_path !== null,
                'createdBy' => $item->creator?->name,
            ],
            'movements' => StockMovement::query()->where('inventory_item_id', $item->getKey())->with(['item:id,public_id,name,sku', 'performer:id,name', 'purchase:id,public_id,reference', 'sale:id,public_id,reference'])
                ->orderByDesc('occurred_at')->orderByDesc('id')->limit(50)->get()->map(fn (StockMovement $m) => $reports->movementRow($m))->all(),
            'totals' => [
                'purchased' => (int) InventoryPurchaseItem::query()->where('inventory_item_id', $item->getKey())->whereHas('purchase', fn ($q) => $q->where('status', PurchaseStatus::Received->value))->sum('quantity'),
                'sold' => (int) InventorySaleItem::query()->where('inventory_item_id', $item->getKey())->whereHas('sale', fn ($q) => $q->where('status', SaleStatus::Completed->value))->sum('quantity'),
            ],
            'can' => [
                'manage' => $user->hasPermissionTo(Permission::InventoryManage->value),
                'adjust' => $user->hasPermissionTo(Permission::InventoryStockAdjust->value),
                'sell' => $user->hasPermissionTo(Permission::InventorySalesManage->value) && $item->status === RecordStatus::Active,
            ],
        ]);
    }

    public function edit(InventoryItem $item): Response
    {
        $item->load('supplier:id,public_id');

        return Inertia::render('school/inventory/items/edit', [
            'item' => ['id' => $item->public_id, 'name' => $item->name, 'quantity' => (int) $item->quantity_on_hand, 'hasImage' => $item->image_path !== null, 'form' => [
                'inventory_category_id' => (string) $item->inventory_category_id, 'name' => $item->name, 'sku' => $item->sku, 'description' => $item->description ?? '',
                'unit' => $item->unit, 'purchase_price' => (string) $item->purchase_price, 'selling_price' => (string) $item->selling_price,
                'minimum_stock' => (string) $item->minimum_stock, 'reorder_level' => (string) $item->reorder_level,
                'supplier_id' => $item->supplier?->public_id ?? '', 'status' => $item->status->value,
            ]],
            'options' => $this->formOptions(),
            'currency' => $this->currency(),
        ]);
    }

    public function update(Request $request, InventoryItem $item): RedirectResponse
    {
        $this->catalogue->saveItem($request->user(), $request->validate($this->catalogue->itemRules($item)), $item);

        return redirect("/school/inventory/items/{$item->public_id}")->with('success', 'Item saved.');
    }

    public function image(InventoryItem $item, SchoolStorage $storage): StreamedResponse
    {
        abort_if($item->image_path === null, 404);
        $path = $storage->assertOwned($item->image_path);

        return $storage->disk()->response($path, null, ['Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function categories(): Response
    {
        $this->catalogue->ensureDefaultCategories();

        return Inertia::render('school/inventory/categories/index', [
            'categories' => InventoryCategory::query()->withCount('items')->orderBy('name')->get()->map(fn (InventoryCategory $c) => [
                'id' => $c->getKey(), 'name' => $c->name, 'description' => $c->description, 'status' => $c->status->value, 'items' => $c->items_count,
            ])->all(),
            'statuses' => RecordStatus::options(),
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $category = $this->catalogue->saveCategory($request->user(), $request->validate($this->catalogue->categoryRules()));

        return back()->with('success', "{$category->name} added.");
    }

    public function updateCategory(Request $request, InventoryCategory $category): RedirectResponse
    {
        $this->catalogue->saveCategory($request->user(), $request->validate($this->catalogue->categoryRules($category)), $category);

        return back()->with('success', 'Category saved.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(InventoryItem $i): array
    {
        return [
            'id' => $i->public_id,
            'name' => $i->name,
            'sku' => $i->sku,
            'category' => $i->category?->name,
            'unit' => $i->unit,
            'quantity' => (int) $i->quantity_on_hand,
            'minimumStock' => (int) $i->minimum_stock,
            'reorderLevel' => (int) $i->reorder_level,
            'sellingPrice' => (string) $i->selling_price,
            'averageCost' => (string) $i->average_cost,
            'status' => $i->status->value,
            'stock' => match (true) {
                $i->status !== RecordStatus::Active => 'inactive',
                (int) $i->quantity_on_hand === 0 => 'out_of_stock',
                $i->isLowStock() => 'low_stock',
                default => 'in_stock',
            },
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function categoryOptions(bool $activeOnly = true): array
    {
        return InventoryCategory::query()->when($activeOnly, fn ($q) => $q->where('status', RecordStatus::Active->value))->orderBy('name')->get(['id', 'name'])
            ->map(fn (InventoryCategory $c) => ['value' => (string) $c->getKey(), 'label' => $c->name])->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return ['categories' => $this->categoryOptions(), 'suppliers' => $this->supplierOptions(), 'statuses' => RecordStatus::options()];
    }
}
