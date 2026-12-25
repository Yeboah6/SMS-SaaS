<?php

namespace App\Services\Inventory;

use App\Enums\Finance\FeePaymentSource;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Inventory\SaleStatus;
use App\Enums\Inventory\StockMovementType;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePaymentAllocation;
use App\Models\Finance\SchoolPaymentMethod;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventorySale;
use App\Models\Inventory\InventorySaleItem;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Finance\FeeInvoiceService;
use App\Services\Finance\FeePaymentService;
use App\Services\Finance\FeeSetupService;
use App\Services\Finance\FinanceSettings;
use App\Services\Finance\PaymentMethodService;
use App\Services\People\AuthorizesActions;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Selling books and supplies to students. Prices come from the items (never from the browser), the items are locked
 * while stock is checked and taken, so two sales can never sell the same last unit, and every sale puts a sale
 * invoice on the student's account. Paid at once: a payment (with a receipt) is allocated to that invoice. On credit
 * (only when the school allows it): the invoice stays open on the student's account and is paid like any other.
 * A discount needs finance.discounts.manage. Voiding a sale puts the stock back, reverses its payment (which also
 * needs finance.payments.reverse) and cancels its invoice.
 */
class SaleService
{
    use AuthorizesActions;

    public function __construct(
        private readonly FinanceSettings $settings,
        private readonly StockLedger $ledger,
        private readonly FeeInvoiceService $invoices,
        private readonly FeePaymentService $payments,
        private readonly PaymentMethodService $methods,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'student_id' => ['required', 'string'],
            'sale_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.inventory_item_id' => ['required', 'string', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'discount_amount' => ['nullable', 'string', FeeSetupService::AMOUNT],
            'payment' => ['required', 'in:paid,credit'],
            'amount_paid' => ['nullable', 'string', FeeSetupService::AMOUNT],
            'school_payment_method_id' => ['nullable', 'integer', 'required_if:payment,paid'],
            'transaction_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function sell(User $actor, array $data): InventorySale
    {
        $this->authorize($actor, Permission::InventorySalesManage);
        $currency = $this->settings->currency();
        $student = Student::query()->where('public_id', $data['student_id'])->first()
            ?? throw ValidationException::withMessages(['student_id' => 'Choose a student of this school.']);
        $discount = Money::of($data['discount_amount'] ?? '0', $currency)->round();

        if ($discount->isPositive()) {
            $this->authorize($actor, Permission::FinanceDiscountsManage, 'You are not allowed to give discounts on sales.');
        }

        $credit = $data['payment'] === 'credit';

        if ($credit && ! $this->settings->policy()['allow_credit_sales']) {
            throw ValidationException::withMessages(['payment' => 'This school does not allow credit sales. Take the payment now.']);
        }

        $method = ! $credit || ! empty($data['amount_paid']) ? $this->methods->usable($data['school_payment_method_id'] ?? null) : null;
        $wanted = collect($data['items'])->map(fn ($row) => ['public_id' => (string) $row['inventory_item_id'], 'quantity' => (int) $row['quantity']]);
        $ids = InventoryItem::query()->whereIn('public_id', $wanted->pluck('public_id'))->pluck('id', 'public_id');

        if ($ids->count() !== $wanted->count()) {
            throw ValidationException::withMessages(['items' => 'Choose items of this school.']);
        }

        return DB::transaction(function () use ($actor, $data, $currency, $student, $discount, $credit, $method, $wanted, $ids): InventorySale {
            $items = $this->ledger->lock($ids->values()->all());
            $lines = [];
            $subtotal = Money::zero($currency);

            foreach ($wanted as $i => $row) {
                $item = $items[$ids[$row['public_id']]];

                if ($item->status !== RecordStatus::Active) {
                    throw ValidationException::withMessages(["items.{$i}.inventory_item_id" => "{$item->name} is not for sale."]);
                }

                if ($row['quantity'] > $item->quantity_on_hand) {
                    throw ValidationException::withMessages(["items.{$i}.quantity" => "Only {$item->quantity_on_hand} {$item->unit}(s) of {$item->name} in stock."]);
                }

                $price = Money::of($item->selling_price, $currency);
                $lineTotal = $price->times($row['quantity']);
                $lines[] = ['item' => $item, 'quantity' => $row['quantity'], 'price' => $price, 'total' => $lineTotal];
                $subtotal = $subtotal->plus($lineTotal);
            }

            if (! $discount->isLessThan($subtotal)) {
                throw ValidationException::withMessages(['discount_amount' => 'The discount must be less than the sale total.']);
            }

            $total = $subtotal->minus($discount);
            $paid = $credit ? Money::of($data['amount_paid'] ?? '0', $currency)->round() : $total;

            if ($paid->isGreaterThan($total)) {
                throw ValidationException::withMessages(['amount_paid' => 'The amount paid cannot be more than the sale total.']);
            }

            $reference = $this->settings->nextNumber('inventory_sale');
            $invoice = $this->invoices->createSaleInvoice($actor, $student, array_map(fn ($l) => [
                'description' => $l['item']->name.' ('.$l['item']->sku.')', 'quantity' => $l['quantity'], 'unit_amount' => $l['price'], 'amount' => $l['total'],
            ], $lines), $discount->isPositive() ? $discount : Money::zero($currency), $data['sale_date'], $reference);

            $sale = (new InventorySale)->forceFill([
                'reference' => $reference,
                'student_id' => $student->getKey(),
                'sale_date' => $data['sale_date'],
                'currency' => $currency,
                'subtotal' => $subtotal->amount(),
                'discount_amount' => $discount->amount(),
                'total' => $total->amount(),
                'status' => SaleStatus::Completed,
                'fee_invoice_id' => $invoice->getKey(),
                'notes' => $data['notes'] ?? null,
                'sold_by' => $actor->getKey(),
            ]);
            $sale->save();

            foreach ($lines as $line) {
                $movement = $this->ledger->move($line['item'], StockMovementType::Sale, -$line['quantity'], null, $actor, ['inventory_sale_id' => $sale->getKey()], "Sale {$reference}");
                (new InventorySaleItem)->forceFill([
                    'inventory_sale_id' => $sale->getKey(), 'inventory_item_id' => $line['item']->getKey(), 'quantity' => $line['quantity'],
                    'unit_price' => $line['price']->amount(), 'unit_cost' => (string) $movement->unit_cost, 'line_total' => $line['total']->amount(),
                ])->save();
            }

            if ($paid->isPositive()) {
                $payment = $this->payments->receive($actor, $student, $paid, $method, $this->reference($method, $data['transaction_reference'] ?? null),
                    [['invoice' => $invoice->getKey(), 'amount' => $paid]], FeePaymentSource::Sale, $data['sale_date'], null, "Sale {$reference}");
                $sale->forceFill(['fee_payment_id' => $payment->getKey()])->save();
            }

            $this->audit->record('inventory.sale.completed', $sale, [
                'reference' => $sale->reference, 'total' => $sale->total, 'paid' => $paid->amount(), 'credit' => $credit, 'lines' => count($lines),
            ], null, $actor);

            return $sale;
        });
    }

    public function void(User $actor, InventorySale $sale, string $reason): InventorySale
    {
        $this->authorize($actor, Permission::InventorySalesManage);

        if ($sale->fee_payment_id !== null) {
            $this->authorize($actor, Permission::FinancePaymentsReverse, 'This sale was paid: voiding it reverses the payment, which you are not allowed to do.');
        }

        return DB::transaction(function () use ($actor, $sale, $reason): InventorySale {
            $sale = InventorySale::query()->whereKey($sale->getKey())->lockForUpdate()->firstOrFail();

            if ($sale->status !== SaleStatus::Completed) {
                throw ValidationException::withMessages(['reason' => 'This sale has already been voided.']);
            }

            $others = FeePaymentAllocation::query()->where('fee_invoice_id', $sale->fee_invoice_id)->whereNull('reversed_at')
                ->when($sale->fee_payment_id !== null, fn ($q) => $q->where('fee_payment_id', '!=', $sale->fee_payment_id))->exists();

            if ($others) {
                throw ValidationException::withMessages(['reason' => 'Other payments have been made on this sale\'s invoice. Reverse or refund them first.']);
            }

            if ($sale->payment !== null && in_array($sale->payment->status, [FeePaymentStatus::Confirmed, FeePaymentStatus::PartiallyRefunded], true)) {
                $this->payments->reverse($actor, $sale->payment, "Sale {$sale->reference} voided: {$reason}", true);
            }

            $this->invoices->cancel($actor, FeeInvoice::query()->whereKey($sale->fee_invoice_id)->firstOrFail(), "Sale {$sale->reference} voided: {$reason}", true);
            $lines = InventorySaleItem::query()->where('inventory_sale_id', $sale->getKey())->get();
            $items = $this->ledger->lock($lines->pluck('inventory_item_id')->all());

            foreach ($lines as $line) {
                $this->ledger->move($items[$line->inventory_item_id], StockMovementType::SaleVoid, (int) $line->quantity, (string) BigDecimal::of((string) $line->unit_cost), $actor, ['inventory_sale_id' => $sale->getKey()], "Sale {$sale->reference} voided");
            }

            $sale->forceFill(['status' => SaleStatus::Voided, 'voided_at' => now(), 'voided_by' => $actor->getKey(), 'void_reason' => $reason])->save();
            $this->audit->record('inventory.sale.voided', $sale, ['reference' => $sale->reference, 'reason' => $reason], null, $actor);

            return $sale;
        });
    }

    private function reference(?SchoolPaymentMethod $method, ?string $reference): ?string
    {
        $reference = $reference !== null ? trim($reference) : null;

        if ($method?->requires_reference && ($reference === null || $reference === '')) {
            throw ValidationException::withMessages(['transaction_reference' => "Enter the {$method->name} transaction reference."]);
        }

        return $reference === '' ? null : $reference;
    }
}
