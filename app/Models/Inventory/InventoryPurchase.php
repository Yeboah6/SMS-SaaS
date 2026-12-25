<?php

namespace App\Models\Inventory;

use App\Enums\Inventory\PurchaseStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Finance\Expense;
use App\Models\Finance\FinanceAttachment;
use App\Models\Finance\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Stock bought from a supplier. Stock goes up only when the purchase is received. */
class InventoryPurchase extends Model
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
        return ['status' => PurchaseStatus::class, 'total_cost' => 'decimal:2', 'purchase_date' => 'date', 'received_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InventoryPurchaseItem::class)->orderBy('id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(FinanceAttachment::class)->latest();
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
