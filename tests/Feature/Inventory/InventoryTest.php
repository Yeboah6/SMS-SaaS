<?php

use App\Enums\Finance\ExpenseStatus;
use App\Enums\Finance\FeeInvoiceKind;
use App\Enums\Finance\FeeInvoiceStatus;
use App\Enums\Finance\FeePaymentSource;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Inventory\PurchaseStatus;
use App\Enums\Inventory\SaleStatus;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Finance\Expense;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryPurchase;
use App\Models\Inventory\InventorySale;
use App\Models\Inventory\StockMovement;
use App\Services\Finance\ExpenseService;
use App\Services\Finance\FeePaymentService;
use App\Services\Finance\FinanceReports;
use App\Services\Finance\StudentAccountService;
use App\Services\Inventory\InventoryReports;
use App\Services\Inventory\PurchaseService;
use App\Services\Inventory\SaleService;
use App\Services\Inventory\StockAdjustmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Inventory: books and supplies sold to students (not a library). Stock changes only through the ledger: received
| purchases, sales, voids and adjustments with a reason. Sales land on the student's account.
*/

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    $this->officer = schoolManager($this->bright, SchoolRole::InventoryOfficer);
    $this->book = inventoryItem($this->bright, $this->owner);
    $this->sales = app(SaleService::class);
});

function sell($test, $student, array $lines, array $extra = []): InventorySale
{
    return inSchool($test->bright, fn () => $test->sales->sell($test->owner, $extra + [
        'student_id' => $student->public_id, 'sale_date' => '2027-01-15', 'payment' => 'paid',
        'school_payment_method_id' => paymentMethod($test->bright)->id,
        'items' => collect($lines)->map(fn ($qty, $id) => ['inventory_item_id' => $id, 'quantity' => $qty])->values()->all(),
    ]));
}

it('creates the default categories and keeps item codes unique within a school only', function () {
    expect(inSchool($this->bright, fn () => InventoryCategory::query()->orderBy('name')->pluck('name')->all()))
        ->toBe(['Exercise books', 'Notebooks', 'Other', 'Stationery', 'Textbooks']);

    expect(fn () => inventoryItem($this->bright, $this->owner, ['name' => 'Another', 'sku' => 'exb-40']))->toThrow(ValidationException::class, 'Another item already uses this code.');
    $royal = inventoryItem($this->f['royal'], $this->f['royalOwner']);

    expect($royal->sku)->toBe('EXB-40')
        ->and($this->book->quantity_on_hand)->toBe(0)
        ->and(inSchool($this->bright, fn () => InventoryItem::query()->count()))->toBe(1);

    // The quantity is never a form field: it is prohibited on update and ignored if sent.
    $this->actingAs($this->owner)->put(BRIGHT_SCHOOL."/inventory/items/{$this->book->public_id}", [
        'inventory_category_id' => $this->book->inventory_category_id, 'name' => 'Exercise book', 'sku' => 'EXB-40', 'unit' => 'piece', 'purchase_price' => '3.00',
        'selling_price' => '5.00', 'minimum_stock' => 5, 'reorder_level' => 10, 'status' => 'active', 'opening_quantity' => 50, 'quantity_on_hand' => 500,
    ])->assertSessionHasErrors('opening_quantity');
    expect(stockOf($this->bright, $this->book))->toBe(0);
});

it('adds stock only when a purchase is received, at weighted average cost', function () {
    $service = app(PurchaseService::class);
    $purchase = inSchool($this->bright, fn () => $service->create($this->owner, ['purchase_date' => '2027-01-14', 'supplier_invoice_number' => 'INV-77',
        'items' => [['inventory_item_id' => $this->book->public_id, 'quantity' => 100, 'unit_cost' => '3.00']]]));

    expect($purchase->status)->toBe(PurchaseStatus::Draft)->and((string) $purchase->total_cost)->toBe('300.00')->and(stockOf($this->bright, $this->book))->toBe(0);

    inSchool($this->bright, fn () => $service->receive($this->owner, $purchase));
    receiveStock($this->bright, $this->owner, $this->book, 50, '3.60');
    $item = inSchool($this->bright, fn () => $this->book->fresh());

    // (100 × 3.00 + 50 × 3.60) / 150 = 3.20
    expect($item->quantity_on_hand)->toBe(150)
        ->and((string) $item->average_cost)->toBe('3.2000')
        ->and(InventoryReports::value($item)->__toString())->toBe('480.00')
        ->and(inSchool($this->bright, fn () => StockMovement::query()->where('type', 'purchase')->pluck('quantity_after')->all()))->toBe([100, 150])
        ->and(fn () => inSchool($this->bright, fn () => $service->receive($this->owner, $purchase->fresh())))->toThrow(ValidationException::class, 'Only a draft purchase')
        ->and(fn () => inSchool($this->bright, fn () => $service->cancel($this->owner, $purchase->fresh(), 'Too late')))->toThrow(ValidationException::class, 'Only a draft purchase');
});

it('cancels a draft purchase with a reason and can record a received one as an expense', function () {
    $service = app(PurchaseService::class);
    $draft = inSchool($this->bright, fn () => $service->create($this->owner, ['purchase_date' => '2027-01-14', 'items' => [['inventory_item_id' => $this->book->public_id, 'quantity' => 10, 'unit_cost' => '3.00']]]));

    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/inventory/purchases/{$draft->public_id}/cancel", ['reason' => 'Supplier out of stock'])->assertSessionHasNoErrors();
    expect($draft->refresh()->status)->toBe(PurchaseStatus::Cancelled)->and(stockOf($this->bright, $this->book))->toBe(0);

    $category = inSchool($this->bright, fn () => app(ExpenseService::class)->saveCategory($this->owner, ['name' => 'Stock', 'status' => 'active']));
    $order = inSchool($this->bright, fn () => $service->create($this->owner, ['purchase_date' => '2027-01-14', 'items' => [['inventory_item_id' => $this->book->public_id, 'quantity' => 20, 'unit_cost' => '2.50']]]));

    // The inventory officer may not record expenses, so cannot ask for one.
    $this->actingAs($this->officer)->post(BRIGHT_SCHOOL."/inventory/purchases/{$order->public_id}/receive", ['record_expense' => true, 'expense_category_id' => $category->id])->assertForbidden();
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/inventory/purchases/{$order->public_id}/receive", ['record_expense' => true, 'expense_category_id' => $category->id])->assertSessionHasNoErrors();

    $expense = inSchool($this->bright, fn () => Expense::query()->sole());
    // Phase 11.1: the purchase's expense waits for an approver other than the person who received the purchase, even
    // when that person is the proprietor (before Phase 11.1 an approver's own expense was approved at once).
    expect(stockOf($this->bright, $this->book))->toBe(20)
        ->and((string) $expense->amount)->toBe('50.00')
        ->and($expense->status)->toBe(ExpenseStatus::Pending)
        ->and($expense->recorded_by)->toBe($this->owner->id)
        ->and($order->refresh()->expense_id)->toBe($expense->id);
});

it('adjusts stock only with permission, a reason and a movement that records before and after', function () {
    receiveStock($this->bright, $this->owner, $this->book, 20, '3.00');
    $adjust = fn ($actor, array $data) => inSchool($this->bright, fn () => app(StockAdjustmentService::class)->adjust($actor, $data + ['inventory_item_id' => $this->book->public_id, 'reason' => 'Water damage in the store']));

    expect(fn () => $adjust(schoolManager($this->bright, SchoolRole::Accountant), ['type' => 'damaged', 'direction' => 'decrease', 'quantity' => 1]))->toThrow(AuthorizationException::class)
        ->and(fn () => $adjust($this->officer, ['type' => 'damaged', 'direction' => 'increase', 'quantity' => 1]))->toThrow(ValidationException::class, 'Damaged stock can only go down.')
        ->and(fn () => $adjust($this->officer, ['type' => 'lost', 'direction' => 'decrease', 'quantity' => 21]))->toThrow(ValidationException::class, 'Only 20 piece(s)');

    $this->actingAs($this->officer)->post(BRIGHT_SCHOOL.'/inventory/adjustments', ['inventory_item_id' => $this->book->public_id, 'type' => 'damaged', 'direction' => 'decrease', 'quantity' => 3, 'reason' => ''])
        ->assertSessionHasErrors('reason');
    $this->actingAs($this->officer)->post(BRIGHT_SCHOOL.'/inventory/adjustments', ['inventory_item_id' => $this->book->public_id, 'type' => 'damaged', 'direction' => 'decrease', 'quantity' => 3, 'reason' => 'Water damage in the store'])
        ->assertSessionHasNoErrors()->assertRedirect();
    $movement = $adjust($this->officer, ['type' => 'correction', 'direction' => 'increase', 'quantity' => 2, 'reason' => 'Found in the physical count']);

    $damaged = inSchool($this->bright, fn () => StockMovement::query()->where('type', 'damaged')->sole());
    expect([$damaged->quantity, $damaged->quantity_before, $damaged->quantity_after, $damaged->performed_by])->toBe([-3, 20, 17, $this->officer->id])
        ->and([$movement->quantity_before, $movement->quantity_after])->toBe([17, 19])
        ->and(stockOf($this->bright, $this->book))->toBe(19)
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'inventory.stock.adjusted')->count()))->toBe(2);

    // The ledger has no edit or delete routes.
    $this->actingAs($this->owner)->put(BRIGHT_SCHOOL."/inventory/movements/{$damaged->id}", ['quantity' => 0])->assertNotFound();
    $this->actingAs($this->owner)->delete(BRIGHT_SCHOOL."/inventory/movements/{$damaged->id}")->assertNotFound();
});

it('sells to a student, takes the stock, invoices the account and receipts the payment', function () {
    receiveStock($this->bright, $this->owner, $this->book, 10, '3.00');
    $pen = inventoryItem($this->bright, $this->owner, ['name' => 'Blue pen', 'sku' => 'PEN-B', 'selling_price' => '2.00', 'purchase_price' => '1.00']);
    receiveStock($this->bright, $this->owner, $pen, 30, '1.00');

    $sale = sell($this, $this->f['ama'], [$this->book->public_id => 4, $pen->public_id => 5]);
    $invoice = inSchool($this->bright, fn () => FeeInvoice::query()->whereKey($sale->fee_invoice_id)->sole());
    $payment = inSchool($this->bright, fn () => FeePayment::query()->whereKey($sale->fee_payment_id)->sole());

    expect($sale->reference)->toStartWith('SAL-')
        ->and((string) $sale->total)->toBe('30.00')
        ->and(stockOf($this->bright, $this->book))->toBe(6)
        ->and(stockOf($this->bright, $pen))->toBe(25)
        ->and($invoice->kind)->toBe(FeeInvoiceKind::Sale)
        ->and($invoice->status)->toBe(FeeInvoiceStatus::Paid)
        ->and($payment->source)->toBe(FeePaymentSource::Sale)
        ->and((string) $payment->amount)->toBe('30.00')
        ->and(inSchool($this->bright, fn () => StockMovement::query()->where('type', 'sale')->sum('quantity')))->toEqual(-9);

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/inventory/sales/{$sale->public_id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/inventory/sales/show')->has('sale.lines', 2)->where('sale.balance', '0.00'));
    $pdf = $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/inventory/sales/{$sale->public_id}/receipt")->assertOk();
    expect(str_starts_with($pdf->getContent(), '%PDF-'))->toBeTrue();
});

it('refuses to oversell and sells on credit only where the school allows it', function () {
    receiveStock($this->bright, $this->owner, $this->book, 3, '3.00');

    expect(fn () => sell($this, $this->f['ama'], [$this->book->public_id => 4]))->toThrow(ValidationException::class, 'Only 3 piece(s) of Exercise book (40 leaves) in stock.')
        ->and(fn () => sell($this, $this->f['ama'], [$this->book->public_id => 1], ['payment' => 'credit']))->toThrow(ValidationException::class, 'This school does not allow credit sales.')
        ->and(fn () => sell($this, $this->f['esi'], [$this->book->public_id => 1]))->toThrow(ValidationException::class, 'Choose a student of this school.')
        ->and(stockOf($this->bright, $this->book))->toBe(3);

    financePolicy($this->bright, $this->owner, ['allow_credit_sales' => true]);
    $credit = sell($this, $this->f['ama'], [$this->book->public_id => 2], ['payment' => 'credit', 'amount_paid' => '4.00']);
    $summary = inSchool($this->bright, fn () => app(StudentAccountService::class)->summary($this->f['ama']->fresh()));

    expect($credit->fee_payment_id)->not->toBeNull()
        ->and($summary['balance'])->toBe('6.00')
        ->and(inSchool($this->bright, fn () => FeeInvoice::query()->whereKey($credit->fee_invoice_id)->value('status')))->toBe(FeeInvoiceStatus::PartiallyPaid);
});

it('voids a sale with a reason: stock back, invoice cancelled, payment reversed', function () {
    receiveStock($this->bright, $this->owner, $this->book, 10, '3.00');
    $sale = sell($this, $this->f['kofi'], [$this->book->public_id => 4]);

    $this->actingAs(schoolManager($this->bright, SchoolRole::Bursar))->post(BRIGHT_SCHOOL."/inventory/sales/{$sale->public_id}/void", ['reason' => 'Wrong size'])->assertForbidden();
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/inventory/sales/{$sale->public_id}/void", ['reason' => 'Returned unused the same day'])->assertSessionHasNoErrors();

    expect($sale->refresh()->status)->toBe(SaleStatus::Voided)
        ->and(stockOf($this->bright, $this->book))->toBe(10)
        ->and(inSchool($this->bright, fn () => FeeInvoice::query()->whereKey($sale->fee_invoice_id)->value('status')))->toBe(FeeInvoiceStatus::Cancelled)
        ->and(inSchool($this->bright, fn () => FeePayment::query()->whereKey($sale->fee_payment_id)->value('status')))->toBe(FeePaymentStatus::Reversed)
        ->and(inSchool($this->bright, fn () => app(StudentAccountService::class)->summary($this->f['kofi']->fresh())['balance']))->toBe('0.00')
        ->and(inSchool($this->bright, fn () => StockMovement::query()->where('type', 'sale_void')->sole()->quantity))->toBe(4)
        ->and(fn () => inSchool($this->bright, fn () => $this->sales->void($this->owner, $sale->fresh(), 'Again')))->toThrow(ValidationException::class, 'already been voided');

    // A sale payment is never reversed or refunded on its own: the sale is voided.
    expect(fn () => inSchool($this->bright, fn () => app(FeePaymentService::class)->reverse($this->owner, FeePayment::query()->whereKey($sale->fee_payment_id)->sole(), 'x')))
        ->toThrow(ValidationException::class);
});

it('locks stock rows so concurrent sales cannot both take the last item', function () {
    receiveStock($this->bright, $this->owner, $this->book, 1, '3.00');

    // Both sellers loaded the page while one copy was left; the service re-reads the row under FOR UPDATE.
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = strtolower($query->sql);
    });
    sell($this, $this->f['ama'], [$this->book->public_id => 1]);
    expect(fn () => sell($this, $this->f['kofi'], [$this->book->public_id => 1]))->toThrow(ValidationException::class, 'Only 0 piece(s)');

    expect(collect($queries)->contains(fn ($sql) => str_contains($sql, 'from `inventory_items`') && str_contains($sql, 'for update')))->toBeTrue()
        ->and(stockOf($this->bright, $this->book))->toBe(0)
        ->and(inSchool($this->bright, fn () => InventorySale::query()->count()))->toBe(1);

    // And the database itself refuses a negative quantity.
    expect(fn () => inSchool($this->bright, fn () => DB::table('inventory_items')->where('id', $this->book->id)->update(['quantity_on_hand' => -1])))
        ->toThrow(QueryException::class);
});

it('reports stock, low stock, movements, sales, damage, student purchases and valuation from the ledger', function () {
    receiveStock($this->bright, $this->owner, $this->book, 12, '3.00');
    sell($this, $this->f['ama'], [$this->book->public_id => 3]);
    inSchool($this->bright, fn () => app(StockAdjustmentService::class)->adjust($this->owner, ['inventory_item_id' => $this->book->public_id, 'type' => 'lost', 'direction' => 'decrease', 'quantity' => 1, 'reason' => 'Missing after the count']));
    $run = fn (string $type, array $filters = []) => inSchool($this->bright, fn () => app(InventoryReports::class)->run($type, $filters));

    expect($run('current-stock')['totals'])->toMatchArray(['quantity' => 8, 'value' => '24.00', 'retail' => '40.00'])
        ->and($run('low-stock')['rows'])->toHaveCount(1)
        ->and($run('movements')['rows'])->toHaveCount(3)
        ->and($run('sales')['totals']['total'])->toBe('15.00')
        ->and($run('damaged-lost')['totals'])->toMatchArray(['quantity' => 1, 'value' => '3.00'])
        ->and($run('item-sales')['rows'][0])->toMatchArray(['quantity' => 3, 'sales' => '15.00', 'cost' => '9.00', 'margin' => '6.00'])
        ->and($run('student-purchases')['rows'][0])->toMatchArray(['sales' => 1, 'units' => 3, 'total' => '15.00', 'owing' => '0.00'])
        ->and($run('valuation')['totals']['value'])->toBe('24.00');

    $this->actingAs($this->owner);
    foreach (array_keys(InventoryReports::TYPES) as $type) {
        $this->get(BRIGHT_SCHOOL."/inventory/reports/{$type}")->assertOk()->assertInertia(fn (Assert $page) => $page->component('school/reports/show'));
    }
});

it('renders the inventory pages and finds another school\'s records nowhere', function () {
    receiveStock($this->bright, $this->owner, $this->book, 5, '3.00');
    $sale = sell($this, $this->f['ama'], [$this->book->public_id => 1]);
    $purchase = inSchool($this->bright, fn () => InventoryPurchase::query()->sole());
    $this->actingAs($this->owner);

    foreach ([
        '/inventory/items' => 'school/inventory/items/index', '/inventory/items/create' => 'school/inventory/items/create',
        "/inventory/items/{$this->book->public_id}" => 'school/inventory/items/show', "/inventory/items/{$this->book->public_id}/edit" => 'school/inventory/items/edit',
        '/inventory/categories' => 'school/inventory/categories/index', '/inventory/purchases' => 'school/inventory/purchases/index',
        '/inventory/purchases/create' => 'school/inventory/purchases/create', "/inventory/purchases/{$purchase->public_id}" => 'school/inventory/purchases/show',
        '/inventory/movements' => 'school/inventory/movements/index', '/inventory/adjustments/create' => 'school/inventory/movements/create',
        '/inventory/sales' => 'school/inventory/sales/index', '/inventory/sales/create' => 'school/inventory/sales/create',
        "/inventory/sales/{$sale->public_id}" => 'school/inventory/sales/show', '/inventory/reports' => 'school/reports/index',
        '/suppliers' => 'school/finance/suppliers/index', '/suppliers/create' => 'school/finance/suppliers/create',
    ] as $path => $component) {
        $this->get(BRIGHT_SCHOOL.$path)->assertOk()->assertInertia(fn (Assert $page) => $page->component($component));
    }

    $this->actingAs($this->f['royalOwner']);
    foreach (["/inventory/items/{$this->book->public_id}", "/inventory/purchases/{$purchase->public_id}", "/inventory/sales/{$sale->public_id}", "/inventory/sales/{$sale->public_id}/receipt"] as $path) {
        $this->get(ROYAL_SCHOOL.$path)->assertNotFound();
    }
    $this->post(ROYAL_SCHOOL."/inventory/sales/{$sale->public_id}/void", ['reason' => 'Cross-school attempt'])->assertNotFound();
    $this->post(ROYAL_SCHOOL.'/inventory/adjustments', ['inventory_item_id' => $this->book->public_id, 'type' => 'lost', 'direction' => 'decrease', 'quantity' => 1, 'reason' => 'Cross-school attempt'])
        ->assertSessionHasErrors('inventory_item_id');
    expect(stockOf($this->bright, $this->book))->toBe(4);
});

// Phase 11.1: a received purchase and the expense recorded for it are one piece of spending. Finance totals count it
// once, through the expense, and only after an independent approval; the inventory purchase report shows the same
// purchase as stock received, not as a second expense.
it('counts a received purchase\'s spending once, through its approved expense', function () {
    $service = app(PurchaseService::class);
    $expenses = app(ExpenseService::class);
    $head = schoolManager($this->bright, SchoolRole::Headteacher);
    $category = inSchool($this->bright, fn () => $expenses->saveCategory($this->owner, ['name' => 'Stock', 'status' => 'active']));
    $order = inSchool($this->bright, fn () => $service->create($this->owner, ['purchase_date' => '2027-01-14', 'items' => [['inventory_item_id' => $this->book->public_id, 'quantity' => 20, 'unit_cost' => '2.50']]]));
    inSchool($this->bright, fn () => $service->receive($this->owner, $order, ['record_expense' => true, 'expense_category_id' => $category->id]));
    $expense = inSchool($this->bright, fn () => Expense::query()->sole());
    $spent = fn () => collect(inSchool($this->bright, fn () => app(FinanceReports::class)->run('income-expenditure', ['from' => '2027-01-01', 'to' => '2027-01-31']))['rows'])->keyBy('line');

    // Pending: not counted yet.
    expect($spent()['Total expenditure']['amount'])->toBe('0.00');

    // Its amount follows the purchase; it cannot be raised or lowered on its own.
    expect(fn () => inSchool($this->bright, fn () => $expenses->update($head, $expense, ['expense_category_id' => $category->id, 'description' => 'Stock', 'amount' => '75.00', 'expense_date' => '2027-01-14'])))
        ->toThrow(ValidationException::class, 'its amount stays at the purchase total');

    inSchool($this->bright, fn () => $expenses->approve($head, $expense));
    $purchases = inSchool($this->bright, fn () => app(InventoryReports::class)->run('purchases', ['from' => '2027-01-01', 'to' => '2027-01-31']));

    expect($spent()['Total expenditure']['amount'])->toBe('50.00')
        ->and($spent()['Stock']['amount'])->toBe('50.00')
        ->and($purchases['totals']['total'])->toBe('50.00')
        ->and(inSchool($this->bright, fn () => app(FinanceReports::class)->approvedExpenses('2027-01-01', '2027-01-31')->amount()))->toBe('50.00');

    // The database refuses to link the same expense to a second purchase.
    $other = inSchool($this->bright, fn () => $service->create($this->owner, ['purchase_date' => '2027-01-14', 'items' => [['inventory_item_id' => $this->book->public_id, 'quantity' => 1, 'unit_cost' => '2.50']]]));
    expect(fn () => inSchool($this->bright, fn () => $other->forceFill(['expense_id' => $expense->id])->save()))->toThrow(QueryException::class);
});
