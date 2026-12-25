<?php

namespace App\Services\Inventory;

use App\Enums\Inventory\StockMovementType;
use App\Enums\Permission;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockMovement;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Finance\FeeSetupService;
use App\Services\People\AuthorizesActions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Damaged, lost, counted, returned and other stock changes, each with a reason, by holders of inventory.stock.adjust. */
class StockAdjustmentService
{
    use AuthorizesActions;

    public function __construct(private readonly StockLedger $ledger, private readonly AuditLogger $audit) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'inventory_item_id' => ['required', 'string'],
            'type' => ['required', Rule::in(array_map(fn (StockMovementType $t) => $t->value, StockMovementType::adjustments()))],
            'direction' => ['required', 'in:increase,decrease'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'unit_cost' => ['nullable', 'string', FeeSetupService::AMOUNT],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function adjust(User $actor, array $data): StockMovement
    {
        $this->authorize($actor, Permission::InventoryStockAdjust);
        $type = StockMovementType::from($data['type']);
        $sign = match ($type->direction()) {
            -1 => -1,
            1 => 1,
            default => $data['direction'] === 'increase' ? 1 : -1,
        };

        if ($type->direction() !== 0 && ($data['direction'] === 'increase' ? 1 : -1) !== $sign) {
            throw ValidationException::withMessages(['direction' => $type->direction() === -1 ? "{$type->label()} stock can only go down." : "{$type->label()} stock can only go up."]);
        }

        $item = InventoryItem::query()->where('public_id', $data['inventory_item_id'])->first()
            ?? throw ValidationException::withMessages(['inventory_item_id' => 'Choose an item of this school.']);

        return DB::transaction(function () use ($actor, $data, $type, $sign, $item): StockMovement {
            $locked = $this->ledger->lock([$item->getKey()])[$item->getKey()];
            $movement = $this->ledger->move($locked, $type, $sign * (int) $data['quantity'], $sign > 0 ? ($data['unit_cost'] ?? null) : null, $actor, [], $data['reason']);
            $this->audit->record('inventory.stock.adjusted', $locked, [
                'sku' => $locked->sku, 'type' => $type->value, 'quantity' => $movement->quantity,
                'before' => $movement->quantity_before, 'after' => $movement->quantity_after, 'reason' => $data['reason'],
            ], null, $actor);

            return $movement;
        });
    }
}
