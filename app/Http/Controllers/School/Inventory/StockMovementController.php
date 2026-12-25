<?php

namespace App\Http\Controllers\School\Inventory;

use App\Enums\Inventory\StockMovementType;
use App\Enums\People\RecordStatus;
use App\Http\Controllers\Controller;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockMovement;
use App\Services\Inventory\InventoryReports;
use App\Services\Inventory\StockAdjustmentService;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The stock ledger and stock adjustments (damaged, lost, physical count corrections, returns). The ledger is
 * append-only; every adjustment needs inventory.stock.adjust and a reason, and records the quantity before and after.
 */
class StockMovementController extends Controller
{
    public function index(Request $request, InventoryReports $reports): Response
    {
        $data = $request->validate([
            'type' => ['nullable', Rule::in(StockMovementType::values())],
            'item' => ['nullable', 'string', 'size:26'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer'],
        ]);

        $movements = StockMovement::query()->with(['item:id,public_id,name,sku', 'performer:id,name', 'purchase:id,public_id,reference', 'sale:id,public_id,reference'])
            ->when($data['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($data['item'] ?? null, fn ($q, $id) => $q->whereHas('item', fn ($i) => $i->where('public_id', $id)))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('occurred_at', '>=', $d.' 00:00:00'))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('occurred_at', '<=', $d.' 23:59:59'))
            ->orderByDesc('occurred_at')->orderByDesc('id')->paginate(50)->withQueryString();

        return Inertia::render('school/inventory/movements/index', [
            'movements' => PaginatedProps::from($movements, fn (StockMovement $m) => $reports->movementRow($m)),
            'filters' => ['type' => $data['type'] ?? '', 'item' => $data['item'] ?? '', 'from' => $data['from'] ?? '', 'to' => $data['to'] ?? ''],
            'types' => StockMovementType::options(),
            'items' => $this->itemOptions(false),
            'currency' => $reports->currency(),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('school/inventory/movements/create', [
            'items' => $this->itemOptions(true),
            'types' => array_map(fn (StockMovementType $t) => ['value' => $t->value, 'label' => $t->label(), 'direction' => $t->direction()], StockMovementType::adjustments()),
            'preselect' => (string) $request->query('item', ''),
        ]);
    }

    public function store(Request $request, StockAdjustmentService $adjustments): RedirectResponse
    {
        $movement = $adjustments->adjust($request->user(), $request->validate(StockAdjustmentService::rules()));
        $item = InventoryItem::query()->findOrFail($movement->inventory_item_id);

        return redirect("/school/inventory/items/{$item->public_id}")
            ->with('success', "Stock adjusted: {$item->name} went from {$movement->quantity_before} to {$movement->quantity_after}.");
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function itemOptions(bool $activeOnly): array
    {
        return InventoryItem::query()->when($activeOnly, fn ($q) => $q->where('status', RecordStatus::Active->value))->orderBy('name')
            ->get(['public_id', 'name', 'sku', 'unit', 'quantity_on_hand', 'average_cost'])
            ->map(fn (InventoryItem $i) => ['value' => $i->public_id, 'label' => "{$i->name} ({$i->sku})", 'unit' => $i->unit, 'quantity' => (int) $i->quantity_on_hand, 'averageCost' => (string) $i->average_cost])->all();
    }
}
