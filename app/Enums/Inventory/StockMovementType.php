<?php

namespace App\Enums\Inventory;

use App\Enums\Concerns\HasLabels;

/**
 * Why stock changed. Purchases, sales and voided sales are written by their workflows; the rest are adjustments made by
 * someone holding inventory.stock.adjust, always with a reason.
 */
enum StockMovementType: string
{
    use HasLabels;

    case Purchase = 'purchase';
    case Sale = 'sale';
    case SaleVoid = 'sale_void';
    case Damaged = 'damaged';
    case Lost = 'lost';
    case Correction = 'correction';
    case Returned = 'returned';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Purchase => 'Purchase received',
            self::Sale => 'Sale',
            self::SaleVoid => 'Sale voided',
            self::Damaged => 'Damaged',
            self::Lost => 'Lost',
            self::Correction => 'Physical count correction',
            self::Returned => 'Returned to stock',
            self::Other => 'Other adjustment',
        };
    }

    /**
     * Adjustments a person may record.
     *
     * @return array<int, self>
     */
    public static function adjustments(): array
    {
        return [self::Damaged, self::Lost, self::Correction, self::Returned, self::Other];
    }

    /** -1: only decreases, 1: only increases, 0: either way. */
    public function direction(): int
    {
        return match ($this) {
            self::Damaged, self::Lost, self::Sale => -1,
            self::Purchase, self::Returned, self::SaleVoid => 1,
            self::Correction, self::Other => 0,
        };
    }
}
