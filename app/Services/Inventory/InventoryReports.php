<?php

namespace App\Services\Inventory;

use App\Enums\Inventory\PurchaseStatus;
use App\Enums\Inventory\SaleStatus;
use App\Enums\Inventory\StockMovementType;
use App\Enums\People\RecordStatus;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryPurchase;
use App\Models\Inventory\InventorySale;
use App\Models\Inventory\InventorySaleItem;
use App\Models\Inventory\StockMovement;
use App\Services\Finance\FinanceSettings;
use App\Services\Tenancy\SchoolContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Inventory reports from the stock ledger, purchases and sales. Stock is valued at perpetual weighted average cost
 * (see StockLedger): value = quantity on hand × average cost, rounded to two decimals per item. Each report returns
 * columns, rows and totals in the same shape as the finance reports.
 */
class InventoryReports
{
    public const TYPES = [
        'current-stock' => ['Current stock', 'Every item with its quantity on hand, cost and value.'],
        'low-stock' => ['Low stock', 'Active items at or below their reorder level or minimum stock.'],
        'movements' => ['Stock movements', 'The stock ledger: every change with the quantity before and after.'],
        'purchases' => ['Purchases received', 'Stock received from suppliers.'],
        'sales' => ['Sales', 'Items sold to students.'],
        'damaged-lost' => ['Damaged and lost stock', 'Stock written off as damaged or lost, at cost.'],
        'item-sales' => ['Item sales summary', 'Quantity sold, sales value, cost and margin for each item.'],
        'student-purchases' => ['Student purchases', 'What each student has bought.'],
        'valuation' => ['Stock valuation', 'Stock value by category at weighted average cost.'],
        // Phase 14
        'out-of-stock' => ['Out of stock', 'Active items with nothing on hand, and when they ran out.'],
        'category-performance' => ['Category performance', 'Purchases, sales, margin, write-offs and stock value for each category over a period.'],
    ];

    public function __construct(
        private readonly FinanceSettings $settings,
        private readonly SchoolContext $context,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function run(string $type, array $filters): array
    {
        return match ($type) {
            'current-stock' => $this->currentStock($filters),
            'low-stock' => $this->lowStock(),
            'movements' => $this->movements($filters),
            'purchases' => $this->purchases($filters),
            'sales' => $this->sales($filters),
            'damaged-lost' => $this->damagedLost($filters),
            'item-sales' => $this->itemSales($filters),
            'student-purchases' => $this->studentPurchases($filters),
            'valuation' => $this->valuation(),
            'out-of-stock' => $this->outOfStock($filters),
            'category-performance' => $this->categoryPerformance($filters),
        };
    }

    /** Value of one item's stock at average cost, two decimals. */
    public static function value(InventoryItem $item): BigDecimal
    {
        return BigDecimal::of((string) $item->average_cost)->multipliedBy((int) $item->quantity_on_hand)->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function currentStock(array $filters): array
    {
        $items = InventoryItem::query()->with('category:id,name')
            ->when($filters['category'] ?? null, fn ($q, $id) => $q->where('inventory_category_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderBy('name')->get();
        $value = BigDecimal::zero();
        $retail = BigDecimal::zero();
        $rows = $items->map(function (InventoryItem $item) use (&$value, &$retail) {
            $itemValue = self::value($item);
            $itemRetail = BigDecimal::of((string) $item->selling_price)->multipliedBy((int) $item->quantity_on_hand);
            $value = $value->plus($itemValue);
            $retail = $retail->plus($itemRetail);

            return [
                'item' => $item->name, 'link' => "/school/inventory/items/{$item->public_id}", 'sku' => $item->sku, 'category' => $item->category?->name,
                'unit' => $item->unit, 'quantity' => (int) $item->quantity_on_hand, 'average' => $this->money($item->average_cost), 'value' => (string) $itemValue,
                'price' => (string) $item->selling_price, 'retail' => (string) $itemRetail->toScale(2), 'stock' => $this->stockState($item),
            ];
        });

        return [
            'columns' => [
                $this->col('item', 'Item'), $this->col('sku', 'SKU'), $this->col('category', 'Category'), $this->col('unit', 'Unit'),
                $this->col('quantity', 'On hand', 'number'), $this->col('average', 'Average cost', 'money'), $this->col('value', 'Stock value', 'money'),
                $this->col('price', 'Selling price', 'money'), $this->col('retail', 'Value at selling price', 'money'), $this->col('stock', 'Stock', 'status'),
            ],
            'rows' => $rows->all(),
            'totals' => ['item' => $items->count().' items', 'quantity' => $items->sum('quantity_on_hand'), 'value' => (string) $value->toScale(2), 'retail' => (string) $retail->toScale(2)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function lowStock(): array
    {
        $items = InventoryItem::query()->where('status', RecordStatus::Active->value)->with(['category:id,name', 'supplier:id,name'])->orderBy('name')->get()
            ->filter(fn (InventoryItem $i) => $i->isLowStock())->values();

        return [
            'columns' => [
                $this->col('item', 'Item'), $this->col('sku', 'SKU'), $this->col('category', 'Category'), $this->col('quantity', 'On hand', 'number'),
                $this->col('minimum', 'Minimum stock', 'number'), $this->col('reorder', 'Reorder level', 'number'), $this->col('supplier', 'Usual supplier'), $this->col('stock', 'Stock', 'status'),
            ],
            'rows' => $items->map(fn (InventoryItem $i) => [
                'item' => $i->name, 'link' => "/school/inventory/items/{$i->public_id}", 'sku' => $i->sku, 'category' => $i->category?->name,
                'quantity' => (int) $i->quantity_on_hand, 'minimum' => (int) $i->minimum_stock, 'reorder' => (int) $i->reorder_level,
                'supplier' => $i->supplier?->name, 'stock' => $this->stockState($i),
            ])->all(),
            'totals' => ['item' => $items->count().' items'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function movements(array $filters): array
    {
        [$from, $to] = $this->period($filters, 30);
        $movements = StockMovement::query()->with(['item:id,public_id,name,sku', 'performer:id,name', 'purchase:id,public_id,reference', 'sale:id,public_id,reference'])
            ->whereBetween('occurred_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->when($filters['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($filters['item'] ?? null, fn ($q, $id) => $q->whereHas('item', fn ($i) => $i->where('public_id', $id)))
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(2000)->get();

        return [
            'columns' => [
                $this->col('date', 'When', 'datetime'), $this->col('item', 'Item'), $this->col('type', 'Movement'), $this->col('quantity', 'Change', 'number'),
                $this->col('before', 'Before', 'number'), $this->col('after', 'After', 'number'), $this->col('cost', 'Unit cost', 'money'),
                $this->col('source', 'Source'), $this->col('reason', 'Reason'), $this->col('by', 'By'),
            ],
            'rows' => $movements->map(fn (StockMovement $m) => $this->movementRow($m))->all(),
            'totals' => ['item' => $movements->count().' movements'],
            'period' => ['from' => $from, 'to' => $to],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function movementRow(StockMovement $m): array
    {
        return [
            'date' => $m->occurred_at?->toIso8601String(), 'item' => $m->item ? "{$m->item->name} ({$m->item->sku})" : null,
            'link' => $m->item ? "/school/inventory/items/{$m->item->public_id}" : null, 'type' => $m->type->label(), 'typeValue' => $m->type->value,
            'quantity' => ($m->quantity > 0 ? '+' : '').$m->quantity, 'before' => $m->quantity_before, 'after' => $m->quantity_after,
            'cost' => $this->money($m->unit_cost), 'source' => $m->purchase?->reference ?? $m->sale?->reference, 'reason' => $m->reason, 'by' => $m->performer?->name,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function purchases(array $filters): array
    {
        [$from, $to] = $this->period($filters, 365);
        $purchases = InventoryPurchase::query()->where('status', PurchaseStatus::Received->value)->whereBetween('purchase_date', [$from, $to])
            ->withSum('items as units', 'quantity')->with(['supplier:id,name', 'receiver:id,name'])->orderBy('purchase_date')->orderBy('id')->get();

        return [
            'columns' => [
                $this->col('date', 'Purchase date', 'date'), $this->col('reference', 'Reference'), $this->col('supplier', 'Supplier'), $this->col('invoice', 'Supplier invoice'),
                $this->col('units', 'Units', 'number'), $this->col('total', 'Total cost', 'money'), $this->col('received', 'Received', 'datetime'), $this->col('by', 'Received by'),
            ],
            'rows' => $purchases->map(fn (InventoryPurchase $p) => [
                'date' => $p->purchase_date->toDateString(), 'reference' => $p->reference, 'link' => "/school/inventory/purchases/{$p->public_id}",
                'supplier' => $p->supplier?->name, 'invoice' => $p->supplier_invoice_number, 'units' => (int) $p->units, 'total' => (string) $p->total_cost,
                'received' => $p->received_at?->toIso8601String(), 'by' => $p->receiver?->name,
            ])->all(),
            'totals' => ['reference' => $purchases->count().' purchases', 'units' => (int) $purchases->sum('units'), 'total' => $this->sum($purchases, 'total_cost')],
            'period' => ['from' => $from, 'to' => $to],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function sales(array $filters): array
    {
        [$from, $to] = $this->period($filters, 30);
        $sales = InventorySale::query()->whereBetween('sale_date', [$from, $to])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->withSum('items as units', 'quantity')->with(['student:id,first_name,middle_name,last_name,admission_number', 'seller:id,name', 'invoice:id,amount_paid,total'])
            ->orderBy('sale_date')->orderBy('id')->get();
        $completed = $sales->filter(fn (InventorySale $s) => $s->status === SaleStatus::Completed);

        return [
            'columns' => [
                $this->col('date', 'Date', 'date'), $this->col('reference', 'Sale'), $this->col('student', 'Student'), $this->col('units', 'Units', 'number'),
                $this->col('subtotal', 'Subtotal', 'money'), $this->col('discount', 'Discount', 'money'), $this->col('total', 'Total', 'money'),
                $this->col('paid', 'Paid', 'money'), $this->col('status', 'Status', 'status'), $this->col('by', 'Sold by'),
            ],
            'rows' => $sales->map(fn (InventorySale $s) => [
                'date' => $s->sale_date->toDateString(), 'reference' => $s->reference, 'link' => "/school/inventory/sales/{$s->public_id}",
                'student' => $this->studentLabel($s->student), 'units' => (int) $s->units, 'subtotal' => (string) $s->subtotal, 'discount' => (string) $s->discount_amount,
                'total' => (string) $s->total, 'paid' => $s->status === SaleStatus::Completed ? (string) $s->invoice?->amount_paid : '0.00', 'status' => $s->status->value, 'by' => $s->seller?->name,
            ])->all(),
            'totals' => [
                'reference' => $sales->count().' sales', 'units' => (int) $completed->sum('units'), 'subtotal' => $this->sum($completed, 'subtotal'),
                'discount' => $this->sum($completed, 'discount_amount'), 'total' => $this->sum($completed, 'total'),
            ],
            'summary' => [['label' => 'Totals leave out voided sales', 'value' => ($sales->count() - $completed->count()).' voided']],
            'period' => ['from' => $from, 'to' => $to],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function damagedLost(array $filters): array
    {
        [$from, $to] = $this->period($filters, 365);
        $movements = StockMovement::query()->whereIn('type', [StockMovementType::Damaged->value, StockMovementType::Lost->value])
            ->whereBetween('occurred_at', [$from.' 00:00:00', $to.' 23:59:59'])->with(['item:id,public_id,name,sku', 'performer:id,name'])
            ->orderByDesc('occurred_at')->get();
        $total = BigDecimal::zero();
        $rows = $movements->map(function (StockMovement $m) use (&$total) {
            $value = BigDecimal::of((string) $m->unit_cost)->multipliedBy(abs($m->quantity))->toScale(2, RoundingMode::HalfUp);
            $total = $total->plus($value);

            return [
                'date' => $m->occurred_at?->toIso8601String(), 'item' => $m->item ? "{$m->item->name} ({$m->item->sku})" : null,
                'link' => $m->item ? "/school/inventory/items/{$m->item->public_id}" : null, 'type' => $m->type->label(), 'quantity' => abs($m->quantity),
                'cost' => $this->money($m->unit_cost), 'value' => (string) $value, 'reason' => $m->reason, 'by' => $m->performer?->name,
            ];
        });

        return [
            'columns' => [
                $this->col('date', 'When', 'datetime'), $this->col('item', 'Item'), $this->col('type', 'Type'), $this->col('quantity', 'Quantity', 'number'),
                $this->col('cost', 'Unit cost', 'money'), $this->col('value', 'Value at cost', 'money'), $this->col('reason', 'Reason'), $this->col('by', 'Recorded by'),
            ],
            'rows' => $rows->all(),
            'totals' => ['item' => $rows->count().' entries', 'quantity' => $rows->sum('quantity'), 'value' => (string) $total->toScale(2)],
            'period' => ['from' => $from, 'to' => $to],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function itemSales(array $filters): array
    {
        [$from, $to] = $this->period($filters, 365);
        $lines = InventorySaleItem::query()->whereHas('sale', fn ($q) => $q->where('status', SaleStatus::Completed->value)->whereBetween('sale_date', [$from, $to]))
            ->with('item:id,public_id,name,sku')->get();
        $rows = $lines->groupBy('inventory_item_id')->map(function (Collection $group) {
            $item = $group->first()->item;
            $sales = $group->reduce(fn (BigDecimal $t, InventorySaleItem $l) => $t->plus((string) $l->line_total), BigDecimal::zero());
            $cost = $group->reduce(fn (BigDecimal $t, InventorySaleItem $l) => $t->plus(BigDecimal::of((string) $l->unit_cost)->multipliedBy($l->quantity)), BigDecimal::zero())->toScale(2, RoundingMode::HalfUp);

            return [
                'item' => $item ? "{$item->name} ({$item->sku})" : null, 'link' => $item ? "/school/inventory/items/{$item->public_id}" : null,
                'quantity' => (int) $group->sum('quantity'), 'sales' => (string) $sales->toScale(2), 'cost' => (string) $cost, 'margin' => (string) $sales->minus($cost)->toScale(2),
            ];
        })->sortByDesc('quantity')->values();
        $sum = fn (string $key) => (string) $rows->reduce(fn (BigDecimal $t, array $r) => $t->plus($r[$key]), BigDecimal::zero())->toScale(2);

        return [
            'columns' => [
                $this->col('item', 'Item'), $this->col('quantity', 'Quantity sold', 'number'), $this->col('sales', 'Sales value', 'money'),
                $this->col('cost', 'Cost of items sold', 'money'), $this->col('margin', 'Margin', 'money'),
            ],
            'rows' => $rows->all(),
            'totals' => ['item' => $rows->count().' items', 'quantity' => $rows->sum('quantity'), 'sales' => $sum('sales'), 'cost' => $sum('cost'), 'margin' => $sum('margin')],
            'summary' => [['label' => 'Sales value', 'value' => 'before sale-level discounts']],
            'period' => ['from' => $from, 'to' => $to],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function studentPurchases(array $filters): array
    {
        [$from, $to] = $this->period($filters, 365);
        $sales = InventorySale::query()->where('status', SaleStatus::Completed->value)->whereBetween('sale_date', [$from, $to])
            ->when($filters['class'] ?? null, fn ($q, $id) => $q->whereHas('invoice', fn ($i) => $i->where('school_class_id', $id)))
            ->withSum('items as units', 'quantity')->with(['student:id,public_id,first_name,middle_name,last_name,admission_number', 'invoice:id,school_class_id,amount_paid,total'])->get();
        $rows = $sales->groupBy('student_id')->map(function (Collection $group) {
            $student = $group->first()->student;
            $total = $group->reduce(fn (BigDecimal $t, InventorySale $s) => $t->plus((string) $s->total), BigDecimal::zero());
            $paid = $group->reduce(fn (BigDecimal $t, InventorySale $s) => $t->plus((string) ($s->invoice?->amount_paid ?? '0')), BigDecimal::zero());

            return [
                'student' => $this->studentLabel($student), 'link' => $student ? "/school/finance/accounts/{$student->public_id}" : null, 'sales' => $group->count(),
                'units' => (int) $group->sum('units'), 'total' => (string) $total->toScale(2), 'paid' => (string) $paid->toScale(2), 'owing' => (string) $total->minus($paid)->toScale(2),
                'last' => $group->max(fn (InventorySale $s) => $s->sale_date->toDateString()),
            ];
        })->sortBy('student')->values();
        $sum = fn (string $key) => (string) $rows->reduce(fn (BigDecimal $t, array $r) => $t->plus($r[$key]), BigDecimal::zero())->toScale(2);

        return [
            'columns' => [
                $this->col('student', 'Student'), $this->col('sales', 'Sales', 'number'), $this->col('units', 'Units', 'number'), $this->col('total', 'Total', 'money'),
                $this->col('paid', 'Paid', 'money'), $this->col('owing', 'Owing', 'money'), $this->col('last', 'Last purchase', 'date'),
            ],
            'rows' => $rows->all(),
            'totals' => ['student' => $rows->count().' students', 'sales' => $rows->sum('sales'), 'units' => $rows->sum('units'), 'total' => $sum('total'), 'paid' => $sum('paid'), 'owing' => $sum('owing')],
            'period' => ['from' => $from, 'to' => $to],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function valuation(): array
    {
        $items = InventoryItem::query()->with('category:id,name')->get();
        $rows = $items->groupBy(fn (InventoryItem $i) => $i->category?->name ?? 'Uncategorised')->sortKeys()->map(function (Collection $group, string $name) {
            $value = $group->reduce(fn (BigDecimal $t, InventoryItem $i) => $t->plus(self::value($i)), BigDecimal::zero());

            return ['category' => $name, 'items' => $group->count(), 'units' => (int) $group->sum('quantity_on_hand'), 'value' => (string) $value->toScale(2)];
        })->values();

        return [
            'columns' => [$this->col('category', 'Category'), $this->col('items', 'Items', 'number'), $this->col('units', 'Units on hand', 'number'), $this->col('value', 'Value at average cost', 'money')],
            'rows' => $rows->all(),
            'totals' => [
                'category' => 'All categories', 'items' => $rows->sum('items'), 'units' => $rows->sum('units'),
                'value' => (string) $rows->reduce(fn (BigDecimal $t, array $r) => $t->plus($r['value']), BigDecimal::zero())->toScale(2),
            ],
            'summary' => [['label' => 'Costing method', 'value' => 'Perpetual weighted average cost: each receipt re-averages the unit cost; issues are costed at the average.']],
        ];
    }

    /**
     * Phase 14. Active items with no stock, with the date of the movement that took them to zero.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function outOfStock(array $filters): array
    {
        $items = InventoryItem::query()->where('status', RecordStatus::Active->value)->where('quantity_on_hand', 0)
            ->when($filters['category'] ?? null, fn ($q, $id) => $q->where('inventory_category_id', $id))
            ->with(['category:id,name', 'supplier:id,name'])
            ->addSelect(['ran_out_at' => StockMovement::query()->select('occurred_at')->whereColumn('inventory_stock_movements.inventory_item_id', 'inventory_items.id')
                ->where('quantity_after', 0)->orderByDesc('occurred_at')->orderByDesc('id')->limit(1)])
            ->orderBy('name')->get();

        return [
            'columns' => [
                $this->col('item', 'Item'), $this->col('sku', 'SKU'), $this->col('category', 'Category'), $this->col('since', 'Out of stock since', 'datetime'),
                $this->col('reorder', 'Reorder level', 'number'), $this->col('supplier', 'Usual supplier'),
            ],
            'rows' => $items->map(fn (InventoryItem $i) => [
                'item' => $i->name, 'link' => "/school/inventory/items/{$i->public_id}", 'sku' => $i->sku, 'category' => $i->category?->name,
                'since' => $i->ran_out_at ? CarbonImmutable::parse($i->ran_out_at)->toIso8601String() : null, 'reorder' => (int) $i->reorder_level,
                'supplier' => $i->supplier?->name,
            ])->all(),
            'totals' => ['item' => $items->count().' items'],
            'summary' => [['label' => 'Items never stocked', 'value' => (string) $items->whereNull('ran_out_at')->count()]],
        ];
    }

    /**
     * Phase 14. Per category over a period: received purchases at cost, completed sales (value, cost of items sold at
     * the average cost recorded on each sale line, margin), damaged and lost stock at cost, and today's stock value.
     * Purchases are shown as stock bought; in the finance reports they count once, through their approved expense.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function categoryPerformance(array $filters): array
    {
        [$from, $to] = $this->period($filters, 365);
        $school = $this->context->idOrFail();
        $purchased = DB::table('inventory_purchase_items')
            ->join('inventory_purchases', 'inventory_purchases.id', '=', 'inventory_purchase_items.inventory_purchase_id')
            ->join('inventory_items', 'inventory_items.id', '=', 'inventory_purchase_items.inventory_item_id')
            ->where('inventory_purchase_items.school_id', $school)->where('inventory_purchases.status', PurchaseStatus::Received->value)
            ->whereBetween('inventory_purchases.purchase_date', [$from, $to])
            ->groupBy('inventory_items.inventory_category_id')
            ->selectRaw('inventory_items.inventory_category_id as category_id, SUM(inventory_purchase_items.quantity) as units, SUM(inventory_purchase_items.line_total) as cost')
            ->get()->keyBy('category_id');
        $sold = DB::table('inventory_sale_items')
            ->join('inventory_sales', 'inventory_sales.id', '=', 'inventory_sale_items.inventory_sale_id')
            ->join('inventory_items', 'inventory_items.id', '=', 'inventory_sale_items.inventory_item_id')
            ->where('inventory_sale_items.school_id', $school)->where('inventory_sales.status', SaleStatus::Completed->value)
            ->whereBetween('inventory_sales.sale_date', [$from, $to])
            ->groupBy('inventory_items.inventory_category_id')
            ->selectRaw('inventory_items.inventory_category_id as category_id, SUM(inventory_sale_items.quantity) as units, SUM(inventory_sale_items.line_total) as sales, SUM(inventory_sale_items.unit_cost * inventory_sale_items.quantity) as cost')
            ->get()->keyBy('category_id');
        $written = DB::table('inventory_stock_movements')
            ->join('inventory_items', 'inventory_items.id', '=', 'inventory_stock_movements.inventory_item_id')
            ->where('inventory_stock_movements.school_id', $school)
            ->whereIn('inventory_stock_movements.type', [StockMovementType::Damaged->value, StockMovementType::Lost->value])
            ->whereBetween('inventory_stock_movements.occurred_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->groupBy('inventory_items.inventory_category_id')
            ->selectRaw('inventory_items.inventory_category_id as category_id, -SUM(inventory_stock_movements.quantity) as units, -SUM(inventory_stock_movements.unit_cost * inventory_stock_movements.quantity) as cost')
            ->get()->keyBy('category_id');
        $items = InventoryItem::query()->get(['id', 'inventory_category_id', 'quantity_on_hand', 'average_cost'])->groupBy('inventory_category_id');
        $categories = InventoryCategory::query()->orderBy('name')->get(['id', 'name']);
        $dec = fn ($v) => BigDecimal::of(is_numeric($v) ? (string) $v : '0')->toScale(2, RoundingMode::HalfUp);

        $rows = $categories->map(function ($c) use ($purchased, $sold, $written, $items, $dec) {
            $sales = $dec($sold[$c->id]->sales ?? 0);
            $cost = $dec($sold[$c->id]->cost ?? 0);
            $value = ($items[$c->id] ?? collect())->reduce(fn (BigDecimal $t, InventoryItem $i) => $t->plus(self::value($i)), BigDecimal::zero());

            return [
                'category' => $c->name, 'bought' => (int) ($purchased[$c->id]->units ?? 0), 'purchaseCost' => (string) $dec($purchased[$c->id]->cost ?? 0),
                'sold' => (int) ($sold[$c->id]->units ?? 0), 'sales' => (string) $sales, 'cost' => (string) $cost, 'margin' => (string) $sales->minus($cost),
                'writtenOff' => (int) ($written[$c->id]->units ?? 0), 'writeOffCost' => (string) $dec($written[$c->id]->cost ?? 0), 'value' => (string) $value->toScale(2),
            ];
        })->filter(fn ($r) => $r['bought'] || $r['sold'] || $r['writtenOff'] || $r['value'] !== '0.00')->values();
        $sum = fn (string $key) => (string) $rows->reduce(fn (BigDecimal $t, array $r) => $t->plus($r[$key]), BigDecimal::zero())->toScale(2);

        return [
            'columns' => [
                $this->col('category', 'Category'), $this->col('bought', 'Units bought', 'number'), $this->col('purchaseCost', 'Purchases at cost', 'money'),
                $this->col('sold', 'Units sold', 'number'), $this->col('sales', 'Sales value', 'money'), $this->col('cost', 'Cost of items sold', 'money'),
                $this->col('margin', 'Margin', 'money'), $this->col('writtenOff', 'Units damaged or lost', 'number'), $this->col('writeOffCost', 'Write-offs at cost', 'money'),
                $this->col('value', 'Stock value today', 'money'),
            ],
            'rows' => $rows->all(),
            'totals' => [
                'category' => 'All categories', 'bought' => $rows->sum('bought'), 'purchaseCost' => $sum('purchaseCost'), 'sold' => $rows->sum('sold'), 'sales' => $sum('sales'),
                'cost' => $sum('cost'), 'margin' => $sum('margin'), 'writtenOff' => $rows->sum('writtenOff'), 'writeOffCost' => $sum('writeOffCost'), 'value' => $sum('value'),
            ],
            'summary' => [['label' => 'Sales value', 'value' => 'before sale-level discounts']],
            'period' => ['from' => $from, 'to' => $to],
            'chart' => ['type' => 'bar', 'x' => 'category', 'money' => true, 'series' => [['key' => 'sales', 'label' => 'Sales value'], ['key' => 'margin', 'label' => 'Margin']]],
            'notes' => ['Purchases are stock bought. In the finance reports a purchase is counted once, through the approved expense it is linked to.'],
        ];
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: string, 1: string}
     */
    private function period(array $filters, int $defaultDays): array
    {
        $to = $filters['to'] ?? CarbonImmutable::today()->toDateString();
        $from = $filters['from'] ?? CarbonImmutable::parse($to)->subDays($defaultDays - 1)->toDateString();

        return [$from, $to];
    }

    private function stockState(InventoryItem $item): string
    {
        return match (true) {
            $item->status !== RecordStatus::Active => 'inactive',
            $item->quantity_on_hand === 0 => 'out_of_stock',
            $item->isLowStock() => 'low_stock',
            default => 'in_stock',
        };
    }

    /**
     * @return array{key: string, label: string, type: string}
     */
    private function col(string $key, string $label, string $type = 'text'): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type];
    }

    private function money(mixed $amount): string
    {
        return (string) BigDecimal::of((string) ($amount ?? '0'))->toScale(2, RoundingMode::HalfUp);
    }

    private function sum(Collection $rows, string $column): string
    {
        return (string) $rows->reduce(fn (BigDecimal $t, $row) => $t->plus((string) ($row->{$column} ?? '0')), BigDecimal::zero())->toScale(2);
    }

    private function studentLabel(mixed $student): ?string
    {
        return $student ? trim($student->full_name.' ('.$student->admission_number.')') : null;
    }

    public function currency(): string
    {
        return $this->settings->currency();
    }
}
