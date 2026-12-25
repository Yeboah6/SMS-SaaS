<?php

namespace App\Models\Inventory;

use App\Enums\People\RecordStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Finance\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A stocked item. quantity_on_hand and average_cost change only in StockLedger, with this row locked and a movement
 * written in the same transaction.
 */
#[Hidden(['image_path'])]
class InventoryItem extends Model
{
    use BelongsToSchool, HasUlids;

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RecordStatus::class,
            'purchase_price' => 'decimal:2',
            'selling_price' => 'decimal:2',
            'average_cost' => 'decimal:4',
            'quantity_on_hand' => 'integer',
            'minimum_stock' => 'integer',
            'reorder_level' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(InventoryCategory::class, 'inventory_category_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class)->orderByDesc('occurred_at')->orderByDesc('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** At or below the reorder level (or the minimum stock when no reorder level is set). */
    public function isLowStock(): bool
    {
        $threshold = max($this->reorder_level, $this->minimum_stock);

        return $threshold > 0 && $this->quantity_on_hand <= $threshold;
    }
}
