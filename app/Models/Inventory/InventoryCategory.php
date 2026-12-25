<?php

namespace App\Models\Inventory;

use App\Enums\People\RecordStatus;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A group of stock items (exercise books, textbooks, stationery, ...). */
class InventoryCategory extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['status' => RecordStatus::class];
    }

    public function items(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }
}
