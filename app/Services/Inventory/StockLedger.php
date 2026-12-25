<?php

namespace App\Services\Inventory;

use App\Enums\Inventory\StockMovementType;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockMovement;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * The only code that changes stock. Each change locks the item row (callers lock first with lock()), refuses to go
 * below zero and writes a movement with the quantities before and after in the same transaction.
 *
 * Costing method: perpetual weighted average cost. A receipt into stock at unit cost c moves the average to
 * (on hand × average + quantity × c) ÷ (on hand + quantity), kept to four decimals; issues (sales, damage, loss)
 * leave the average unchanged and are costed at it. Stock value = on hand × average cost.
 */
class StockLedger
{
    /**
     * Locks items in id order (the same order everywhere, so two sales cannot deadlock).
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, InventoryItem>
     */
    public function lock(array $ids): Collection
    {
        return InventoryItem::query()->whereIn('id', array_values(array_unique($ids)) ?: [0])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * @param  int  $quantity  signed change
     * @param  string|null  $unitCost  cost of units coming in (null: the current average)
     * @param  array{inventory_purchase_id?: int, inventory_sale_id?: int}  $links
     */
    public function move(InventoryItem $item, StockMovementType $type, int $quantity, ?string $unitCost, ?User $actor, array $links = [], ?string $reason = null): StockMovement
    {
        if ($quantity === 0) {
            throw new LogicException('A stock movement needs a quantity.');
        }

        if (($type->direction() === 1 && $quantity < 0) || ($type->direction() === -1 && $quantity > 0)) {
            throw new LogicException("A {$type->value} movement cannot go that way.");
        }

        $before = (int) $item->quantity_on_hand;
        $after = $before + $quantity;

        if ($after < 0) {
            throw ValidationException::withMessages(['quantity' => "Only {$before} {$item->unit}(s) of {$item->name} in stock."]);
        }

        $average = BigDecimal::of((string) $item->average_cost);
        $cost = $quantity > 0 && $unitCost !== null ? BigDecimal::of($unitCost) : $average;

        if ($quantity > 0 && $after > 0) {
            $average = $average->multipliedBy($before)->plus($cost->multipliedBy($quantity))->dividedBy($after, 4, RoundingMode::HalfUp);
        }

        $item->forceFill(['quantity_on_hand' => $after, 'average_cost' => (string) $average->toScale(4, RoundingMode::HalfUp)])->save();

        $movement = (new StockMovement)->forceFill([
            'inventory_item_id' => $item->getKey(),
            'type' => $type,
            'quantity' => $quantity,
            'quantity_before' => $before,
            'quantity_after' => $after,
            'unit_cost' => (string) $cost->toScale(4, RoundingMode::HalfUp),
            'average_cost_after' => (string) $average->toScale(4, RoundingMode::HalfUp),
            'inventory_purchase_id' => $links['inventory_purchase_id'] ?? null,
            'inventory_sale_id' => $links['inventory_sale_id'] ?? null,
            'reason' => $reason,
            'performed_by' => $actor?->getKey(),
            'occurred_at' => now(),
        ]);
        $movement->save();

        return $movement;
    }
}
