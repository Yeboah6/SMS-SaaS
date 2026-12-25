<?php

namespace App\Services\Inventory;

use App\Enums\Inventory\PurchaseStatus;
use App\Enums\Inventory\StockMovementType;
use App\Enums\Permission;
use App\Models\Finance\Supplier;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryPurchase;
use App\Models\Inventory\InventoryPurchaseItem;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Finance\ExpenseService;
use App\Services\Finance\FeeSetupService;
use App\Services\Finance\FinanceSettings;
use App\Services\People\AuthorizesActions;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock purchases. A purchase is drafted (and can be corrected) until it is received; receiving adds the quantities to
 * stock at the purchase's unit costs through the stock ledger, updates each item's last purchase price and, when
 * asked by someone who may record expenses, records the expense for it. A received purchase is never changed; mistakes
 * are corrected with stock adjustments.
 */
class PurchaseService
{
    use AuthorizesActions;

    public function __construct(
        private readonly FinanceSettings $settings,
        private readonly StockLedger $ledger,
        private readonly ExpenseService $expenses,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'supplier_id' => ['nullable', 'string'],
            'purchase_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'supplier_invoice_number' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.inventory_item_id' => ['required', 'string', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.unit_cost' => ['required', 'string', FeeSetupService::AMOUNT],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): InventoryPurchase
    {
        $this->authorize($actor, Permission::InventoryPurchasesManage);

        return DB::transaction(function () use ($actor, $data): InventoryPurchase {
            $purchase = (new InventoryPurchase)->forceFill([
                'reference' => $this->settings->nextNumber('inventory_purchase'),
                'status' => PurchaseStatus::Draft,
                'currency' => $this->settings->currency(),
                'recorded_by' => $actor->getKey(),
            ]);
            $this->fill($purchase, $data);
            $this->audit->record('inventory.purchase.created', $purchase, ['reference' => $purchase->reference, 'total' => $purchase->total_cost], null, $actor);

            return $purchase;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, InventoryPurchase $purchase, array $data): InventoryPurchase
    {
        $this->authorize($actor, Permission::InventoryPurchasesManage);

        return DB::transaction(function () use ($actor, $purchase, $data): InventoryPurchase {
            $purchase = InventoryPurchase::query()->whereKey($purchase->getKey())->lockForUpdate()->firstOrFail();
            $this->assertDraft($purchase);
            $this->fill($purchase, $data);
            $this->audit->record('inventory.purchase.updated', $purchase, ['reference' => $purchase->reference, 'total' => $purchase->total_cost], null, $actor);

            return $purchase;
        });
    }

    /**
     * @param  array{record_expense?: bool, expense_category_id?: int|string|null, school_payment_method_id?: int|string|null}  $options
     */
    public function receive(User $actor, InventoryPurchase $purchase, array $options = []): InventoryPurchase
    {
        $this->authorize($actor, Permission::InventoryPurchasesManage);
        $recordExpense = (bool) ($options['record_expense'] ?? false);

        if ($recordExpense) {
            $this->authorize($actor, Permission::FinanceExpensesManage, 'Only someone who may record expenses can record this purchase as an expense.');
        }

        return DB::transaction(function () use ($actor, $purchase, $options, $recordExpense): InventoryPurchase {
            $purchase = InventoryPurchase::query()->whereKey($purchase->getKey())->lockForUpdate()->firstOrFail();
            $this->assertDraft($purchase);
            $lines = InventoryPurchaseItem::query()->where('inventory_purchase_id', $purchase->getKey())->get();
            $items = $this->ledger->lock($lines->pluck('inventory_item_id')->all());

            foreach ($lines as $line) {
                $item = $items[$line->inventory_item_id];
                $this->ledger->move($item, StockMovementType::Purchase, (int) $line->quantity, (string) $line->unit_cost, $actor, ['inventory_purchase_id' => $purchase->getKey()], "Purchase {$purchase->reference}");
                $item->forceFill(['purchase_price' => $line->unit_cost])->save();
            }

            $purchase->forceFill(['status' => PurchaseStatus::Received, 'received_by' => $actor->getKey(), 'received_at' => now()]);

            if ($recordExpense) {
                $expense = $this->expenses->create($actor, [
                    'expense_category_id' => $options['expense_category_id'] ?? null,
                    'description' => "Stock purchase {$purchase->reference}",
                    'amount' => (string) $purchase->total_cost,
                    'expense_date' => $purchase->purchase_date->toDateString(),
                    'school_payment_method_id' => $options['school_payment_method_id'] ?? null,
                    'supplier_id' => $purchase->supplier?->public_id,
                    'notes' => $purchase->supplier_invoice_number ? "Supplier invoice {$purchase->supplier_invoice_number}" : null,
                ]);
                $purchase->forceFill(['expense_id' => $expense->getKey()]);
            }

            $purchase->save();
            $this->audit->record('inventory.purchase.received', $purchase, ['reference' => $purchase->reference, 'lines' => $lines->count(), 'total' => $purchase->total_cost], null, $actor);

            return $purchase;
        });
    }

    public function cancel(User $actor, InventoryPurchase $purchase, string $reason): InventoryPurchase
    {
        $this->authorize($actor, Permission::InventoryPurchasesManage);
        $this->assertDraft($purchase);
        $purchase->forceFill(['status' => PurchaseStatus::Cancelled, 'cancelled_by' => $actor->getKey(), 'cancelled_at' => now(), 'cancellation_reason' => $reason])->save();
        $this->audit->record('inventory.purchase.cancelled', $purchase, ['reference' => $purchase->reference, 'reason' => $reason], null, $actor);

        return $purchase;
    }

    private function assertDraft(InventoryPurchase $purchase): void
    {
        if ($purchase->status !== PurchaseStatus::Draft) {
            throw ValidationException::withMessages(['status' => 'Only a draft purchase can be changed, received or cancelled.']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fill(InventoryPurchase $purchase, array $data): void
    {
        $supplier = ! empty($data['supplier_id']) ? Supplier::query()->where('public_id', $data['supplier_id'])->first() : null;

        if (! empty($data['supplier_id']) && $supplier === null) {
            throw ValidationException::withMessages(['supplier_id' => 'Choose a supplier of this school.']);
        }

        $currency = $purchase->currency;
        $lines = [];
        $total = Money::zero($currency);

        foreach ($data['items'] as $i => $row) {
            $item = InventoryItem::query()->where('public_id', $row['inventory_item_id'])->first()
                ?? throw ValidationException::withMessages(["items.{$i}.inventory_item_id" => 'Choose an item of this school.']);
            $cost = Money::of($row['unit_cost'], $currency)->round();
            $lineTotal = $cost->times((int) $row['quantity']);
            $lines[] = ['item' => $item, 'quantity' => (int) $row['quantity'], 'unit_cost' => $cost, 'line_total' => $lineTotal];
            $total = $total->plus($lineTotal);
        }

        $purchase->forceFill([
            'supplier_id' => $supplier?->getKey(),
            'purchase_date' => $data['purchase_date'],
            'supplier_invoice_number' => $data['supplier_invoice_number'] ?? null,
            'notes' => $data['notes'] ?? null,
            'total_cost' => $total->amount(),
        ])->save();

        InventoryPurchaseItem::query()->where('inventory_purchase_id', $purchase->getKey())->delete();

        foreach ($lines as $line) {
            (new InventoryPurchaseItem)->forceFill([
                'inventory_purchase_id' => $purchase->getKey(), 'inventory_item_id' => $line['item']->getKey(), 'quantity' => $line['quantity'],
                'unit_cost' => $line['unit_cost']->amount(), 'line_total' => $line['line_total']->amount(),
            ])->save();
        }
    }
}
