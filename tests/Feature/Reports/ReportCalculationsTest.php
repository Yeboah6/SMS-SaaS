<?php

use App\Models\Finance\FeeInvoice;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventorySale;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Finance\FeeInvoiceService;
use App\Services\Finance\FeePaymentService;
use App\Services\Finance\FinanceReports;
use App\Services\Inventory\InventoryCatalogueService;
use App\Services\Inventory\InventoryReports;
use App\Services\Inventory\PurchaseService;
use App\Services\Inventory\SaleService;
use App\Services\Inventory\StockAdjustmentService;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 14.1: the figures of the three reports added in Phase 14 that had no calculation test: billing by fee category
| (billed, collected, outstanding), out of stock, and category performance (weighted average cost). Every record is
| made through the finance and inventory services, and every expected figure is worked out by hand below.
*/

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->royal = $this->f['royal'];
    $this->owner = $this->f['owner'];
    $this->terms = $this->f['brightTerms'];
});

function p141Finance(School $school, string $type, array $filters = []): array
{
    return inSchool($school, fn () => app(FinanceReports::class)->run($type, $filters));
}

function p141Stock(School $school, string $type, array $filters = []): array
{
    return inSchool($school, fn () => app(InventoryReports::class)->run($type, $filters));
}

function p141CategoryId(School $school, string $name): int
{
    return inSchool($school, function () use ($name) {
        app(InventoryCatalogueService::class)->ensureDefaultCategories();

        return (int) InventoryCategory::query()->where('name', $name)->value('id');
    });
}

function p141Item(School $school, User $actor, string $name, string $sku, string $category, array $overrides = []): InventoryItem
{
    return inventoryItem($school, $actor, $overrides + ['name' => $name, 'sku' => $sku, 'inventory_category_id' => p141CategoryId($school, $category)]);
}

/** Buys and receives stock on a given purchase date (the stock goes up only on receipt). */
function p141Purchase(School $school, User $actor, InventoryItem $item, int $quantity, string $unitCost, string $date): void
{
    inSchool($school, function () use ($actor, $item, $quantity, $unitCost, $date) {
        $service = app(PurchaseService::class);
        $service->receive($actor, $service->create($actor, [
            'purchase_date' => $date, 'items' => [['inventory_item_id' => $item->public_id, 'quantity' => $quantity, 'unit_cost' => $unitCost]],
        ]));
    });
}

/** A paid sale at the items' selling prices. */
function p141Sell(School $school, User $actor, $student, array $lines): InventorySale
{
    return inSchool($school, fn () => app(SaleService::class)->sell($actor, [
        'student_id' => $student->public_id, 'sale_date' => '2027-01-15', 'payment' => 'paid', 'school_payment_method_id' => paymentMethod($school)->id,
        'items' => collect($lines)->map(fn ($quantity, $id) => ['inventory_item_id' => $id, 'quantity' => $quantity])->values()->all(),
    ]));
}

function p141Adjust(School $school, User $actor, InventoryItem $item, string $type, string $direction, int $quantity): void
{
    inSchool($school, fn () => app(StockAdjustmentService::class)->adjust($actor, [
        'inventory_item_id' => $item->public_id, 'type' => $type, 'direction' => $direction, 'quantity' => $quantity, 'reason' => 'Stock count on 15 January',
    ]));
}

it('works out billed, collected and outstanding amounts of each fee category from the invoices and their payments', function () {
    $feeding = feeCategory($this->bright, $this->owner, 'Feeding', 'FDG');
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    feeStructure($this->bright, $this->owner, $feeding, $this->f['brightYear'], ['name' => 'Feeding', 'amount' => '200.00']);
    $abena = enrolStudent($this->bright, $this->owner, $this->f['basic2'], $this->f['brightYear'], 'Abena', 'Owusu');
    // Term 2: Ama, Kofi, Yaw and Abena are billed 500.00 tuition + 200.00 feeding. Term 3: Ama only, nothing paid yet.
    billTerm($this->bright, $this->owner, $this->terms[2]);
    billTerm($this->bright, $this->owner, $this->terms[3], ['student_ids' => [$this->f['ama']->public_id]]);
    // Royal Academy bills its own pupil; never part of Bright Future's figures.
    feeStructure($this->royal, $this->f['royalOwner'], $this->f['royalTuition'], $this->f['royalYear']);
    billTerm($this->royal, $this->f['royalOwner'], $this->f['royalTerms'][2]);
    payFees($this->royal, $this->f['royalOwner'], $this->f['esi'], '500.00');

    $amaTerm2 = inSchool($this->bright, fn () => FeeInvoice::query()->where('student_id', $this->f['ama']->id)->where('academic_term_id', $this->terms[2]->id)->sole());
    payFees($this->bright, $this->owner, $this->f['ama'], '700.00', [['invoice_id' => $amaTerm2->public_id, 'amount' => '700.00']]); // paid in full
    payFees($this->bright, $this->owner, $this->f['kofi'], '300.00');                                                                   // paid in part
    $yaw = payFees($this->bright, $this->owner, $this->f['yaw'], '700.00');
    inSchool($this->bright, fn () => app(FeePaymentService::class)->reverse($this->owner, $yaw, 'Recorded against the wrong student')); // unpaid again
    inSchool($this->bright, fn () => app(FeeInvoiceService::class)->cancel($this->owner, invoiceOf($this->bright, $abena), 'Enrolled by mistake')); // left out

    $term2 = p141Finance($this->bright, 'fee-categories', ['term' => $this->terms[2]->id]);
    expect($term2['rows'])->toBe([
        ['category' => 'Feeding', 'invoices' => 3, 'billed' => '600.00', 'discounts' => '0.00', 'scholarships' => '0.00', 'net' => '600.00',
            'collected' => '200.00', 'outstanding' => '200.00', 'partPaid' => '200.00'],
        ['category' => 'Tuition', 'invoices' => 3, 'billed' => '1500.00', 'discounts' => '0.00', 'scholarships' => '0.00', 'net' => '1500.00',
            'collected' => '500.00', 'outstanding' => '500.00', 'partPaid' => '500.00'],
    ])->and($term2['totals'])->toMatchArray(['billed' => '2100.00', 'net' => '2100.00', 'collected' => '700.00', 'outstanding' => '700.00', 'partPaid' => '700.00'])
        // Exact totals on the invoices: Ama 700 + Kofi 300 collected; Kofi 400 + Yaw 700 owed; Kofi's invoice is the part-paid one.
        ->and(collect($term2['summary'])->pluck('value', 'label')->all())->toBe([
            'Collected on these invoices' => 'GHS 1000.00', 'Still owed on these invoices' => 'GHS 1100.00',
            'Invoices paid in part' => '1', 'Paid on invoices paid in part (not split by category)' => 'GHS 300.00',
        ]);

    // The whole year adds Ama's unpaid term 3 invoice (still outstanding in full).
    $year = collect(p141Finance($this->bright, 'fee-categories', ['year' => $this->f['brightYear']->id])['rows'])->keyBy('category');
    expect($year['Tuition'])->toMatchArray(['invoices' => 4, 'billed' => '2000.00', 'collected' => '500.00', 'outstanding' => '1000.00', 'partPaid' => '500.00'])
        ->and($year['Feeding'])->toMatchArray(['invoices' => 4, 'billed' => '800.00', 'collected' => '200.00', 'outstanding' => '400.00', 'partPaid' => '200.00']);

    $term3 = p141Finance($this->bright, 'fee-categories', ['term' => $this->terms[3]->id]);
    expect($term3['totals'])->toMatchArray(['billed' => '700.00', 'collected' => '0.00', 'outstanding' => '700.00', 'partPaid' => '0.00']);

    // One class: Basic 2 is Yaw (his payment reversed); Abena's cancelled invoice stays out.
    $basic2 = p141Finance($this->bright, 'fee-categories', ['term' => $this->terms[2]->id, 'class' => $this->f['basic2']->id]);
    expect(collect($basic2['rows'])->pluck('invoices', 'category')->all())->toBe(['Feeding' => 1, 'Tuition' => 1])
        ->and($basic2['totals'])->toMatchArray(['billed' => '700.00', 'collected' => '0.00', 'outstanding' => '700.00']);

    // The page shows the same figures with the term as its period; another school's term or class is refused.
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/reports/fee-categories?term={$this->terms[2]->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('result.rows', $term2['rows'])->where('result.totals.collected', '700.00')
            ->where('result.period.label', fn ($label) => str_starts_with($label, 'Billed for Term 2')));
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/reports/fee-categories?term={$this->f['royalTerms'][2]->id}")->assertSessionHasErrors('term');
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/reports/fee-categories?class={$this->f['royalClass']->id}")->assertSessionHasErrors('class');

    // Royal Academy's own report has only its own invoice, paid in full.
    expect(p141Finance($this->royal, 'fee-categories')['totals'])->toMatchArray(['billed' => '500.00', 'collected' => '500.00', 'outstanding' => '0.00']);
});

it('lists exactly the active items with nothing on hand, following every stock movement', function () {
    $book = p141Item($this->bright, $this->owner, 'Exercise book', 'EXB-1', 'Exercise books');
    p141Purchase($this->bright, $this->owner, $book, 10, '3.00', '2027-01-10');
    p141Adjust($this->bright, $this->owner, $book, 'lost', 'decrease', 10);                       // all ten lost: out of stock
    $ruler = p141Item($this->bright, $this->owner, 'Ruler', 'RUL-1', 'Stationery');
    p141Purchase($this->bright, $this->owner, $ruler, 5, '1.00', '2027-01-10');                    // in stock
    p141Item($this->bright, $this->owner, 'Pencil', 'PEN-1', 'Stationery');                        // never stocked
    p141Item($this->bright, $this->owner, 'Old atlas', 'ATL-1', 'Textbooks', ['status' => 'inactive']); // no stock, but not for sale
    $maths = p141Item($this->bright, $this->owner, 'Maths textbook', 'MTB-1', 'Textbooks');
    p141Purchase($this->bright, $this->owner, $maths, 2, '20.00', '2027-01-10');
    p141Sell($this->bright, $this->owner, $this->f['ama'], [$maths->public_id => 2]);              // sold out
    $science = p141Item($this->bright, $this->owner, 'Science textbook', 'SCI-1', 'Textbooks');
    p141Purchase($this->bright, $this->owner, $science, 1, '20.00', '2027-01-10');
    p141Sell($this->bright, $this->owner, $this->f['kofi'], [$science->public_id => 1]);           // sold out ...
    p141Adjust($this->bright, $this->owner, $science, 'correction', 'increase', 1);                // ... and found at the count
    inventoryItem($this->royal, $this->f['royalOwner'], ['name' => 'Royal reader', 'sku' => 'ROY-1']); // another school's empty item

    $report = p141Stock($this->bright, 'out-of-stock');
    $rows = collect($report['rows'])->keyBy('item');
    expect($rows->keys()->all())->toBe(['Exercise book', 'Maths textbook', 'Pencil'])
        ->and($rows['Exercise book'])->toMatchArray(['sku' => 'EXB-1', 'category' => 'Exercise books', 'reorder' => 10])
        ->and($rows['Exercise book']['since'])->toStartWith('2027-01-15')
        ->and($rows['Maths textbook']['since'])->toStartWith('2027-01-15')
        ->and($rows['Pencil']['since'])->toBeNull()
        ->and($report['totals']['item'])->toBe('3 items')
        ->and(collect($report['summary'])->pluck('value', 'label')->all())->toBe(['Items never stocked' => '1'])
        ->and([stockOf($this->bright, $ruler), stockOf($this->bright, $science), stockOf($this->bright, $book)])->toBe([5, 1, 0]);

    $stationery = p141CategoryId($this->bright, 'Stationery');
    expect(collect(p141Stock($this->bright, 'out-of-stock', ['category' => $stationery])['rows'])->pluck('item')->all())->toBe(['Pencil'])
        ->and(collect(p141Stock($this->bright, 'out-of-stock', ['category' => p141CategoryId($this->bright, 'Textbooks')])['rows'])->pluck('item')->all())->toBe(['Maths textbook']);

    // Restocking takes an item off the list.
    p141Purchase($this->bright, $this->owner, $book, 4, '3.00', '2027-01-15');
    expect(collect(p141Stock($this->bright, 'out-of-stock')['rows'])->pluck('item')->all())->toBe(['Maths textbook', 'Pencil']);

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/inventory/reports/out-of-stock?category={$stationery}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('result.rows', fn ($rows) => collect($rows)->pluck('item')->all() === ['Pencil']));
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/inventory/reports/out-of-stock?category='.p141CategoryId($this->royal, 'Stationery'))->assertSessionHasErrors('category');
    expect(collect(p141Stock($this->royal, 'out-of-stock')['rows'])->pluck('item')->all())->toBe(['Royal reader']);
});

it('works out purchases, sales, cost of sales at weighted average cost, write-offs and stock value per category', function () {
    $book = p141Item($this->bright, $this->owner, 'Exercise book', 'EXB-1', 'Exercise books', ['selling_price' => '5.00']);
    p141Purchase($this->bright, $this->owner, $book, 10, '3.00', '2027-01-05');
    p141Purchase($this->bright, $this->owner, $book, 10, '4.00', '2027-01-06');      // average (10 × 3.00 + 10 × 4.00) ÷ 20 = 3.50
    $ruler = p141Item($this->bright, $this->owner, 'Ruler', 'RUL-1', 'Stationery', ['selling_price' => '3.00']);
    p141Purchase($this->bright, $this->owner, $ruler, 4, '2.00', '2026-12-01');      // before January
    p141Purchase($this->bright, $this->owner, $ruler, 4, '1.00', '2027-01-05');      // average (4 × 2.00 + 4 × 1.00) ÷ 8 = 1.50
    p141Sell($this->bright, $this->owner, $this->f['ama'], [$book->public_id => 4, $ruler->public_id => 2]);
    p141Adjust($this->bright, $this->owner, $book, 'damaged', 'decrease', 2);
    $voided = p141Sell($this->bright, $this->owner, $this->f['kofi'], [$book->public_id => 2]);
    inSchool($this->bright, fn () => app(SaleService::class)->void($this->owner, $voided, 'Sold to the wrong student'));
    // Royal Academy's stock never shows here.
    $royalBook = p141Item($this->royal, $this->f['royalOwner'], 'Royal exercise book', 'REX-1', 'Exercise books');
    p141Purchase($this->royal, $this->f['royalOwner'], $royalBook, 5, '9.00', '2027-01-05');
    p141Adjust($this->royal, $this->f['royalOwner'], $royalBook, 'damaged', 'decrease', 1);

    expect(inSchool($this->bright, fn () => InventoryItem::query()->whereIn('id', [$book->id, $ruler->id])->orderBy('id')->pluck('average_cost')->all()))
        ->toBe(['3.5000', '1.5000']);

    $january = p141Stock($this->bright, 'category-performance', ['from' => '2027-01-01', 'to' => '2027-01-31']);
    expect($january['rows'])->toBe([
        // Bought 20 for 70.00; sold 4 for 20.00 at a cost of 4 × 3.50; 2 damaged at 3.50; the voided sale is not counted
        // and its 2 books came back; 14 left at 3.50.
        ['category' => 'Exercise books', 'bought' => 20, 'purchaseCost' => '70.00', 'sold' => 4, 'sales' => '20.00', 'cost' => '14.00',
            'margin' => '6.00', 'writtenOff' => 2, 'writeOffCost' => '7.00', 'value' => '49.00'],
        // Bought 4 for 4.00 in January (December's purchase is outside the period); sold 2 for 6.00 at 2 × 1.50; 6 left.
        ['category' => 'Stationery', 'bought' => 4, 'purchaseCost' => '4.00', 'sold' => 2, 'sales' => '6.00', 'cost' => '3.00',
            'margin' => '3.00', 'writtenOff' => 0, 'writeOffCost' => '0.00', 'value' => '9.00'],
    ])->and($january['totals'])->toBe(['category' => 'All categories', 'bought' => 24, 'purchaseCost' => '74.00', 'sold' => 6, 'sales' => '26.00',
        'cost' => '17.00', 'margin' => '9.00', 'writtenOff' => 2, 'writeOffCost' => '7.00', 'value' => '58.00'])
        ->and($january['period'])->toBe(['from' => '2027-01-01', 'to' => '2027-01-31']);

    // December: only the first ruler purchase; stock value is always today's.
    $december = collect(p141Stock($this->bright, 'category-performance', ['from' => '2026-12-01', 'to' => '2026-12-31'])['rows'])->keyBy('category');
    expect($december['Stationery'])->toMatchArray(['bought' => 4, 'purchaseCost' => '8.00', 'sold' => 0, 'sales' => '0.00', 'value' => '9.00'])
        ->and($december['Exercise books'])->toMatchArray(['bought' => 0, 'sold' => 0, 'writtenOff' => 0, 'value' => '49.00']);

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/inventory/reports/category-performance?from=2027-01-01&to=2027-01-31')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('result.rows', $january['rows'])->where('result.totals.margin', '9.00'));
    expect(p141Stock($this->royal, 'category-performance', ['from' => '2027-01-01', 'to' => '2027-01-31'])['rows'])
        ->toBe([['category' => 'Exercise books', 'bought' => 5, 'purchaseCost' => '45.00', 'sold' => 0, 'sales' => '0.00', 'cost' => '0.00',
            'margin' => '0.00', 'writtenOff' => 1, 'writeOffCost' => '9.00', 'value' => '36.00']]);
});
