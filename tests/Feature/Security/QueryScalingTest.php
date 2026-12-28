<?php

use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\Inventory\InventoryItem;
use App\Models\People\Student;
use Illuminate\Support\Facades\DB;

/*
| Phase 15: the busiest school list pages make the same number of database queries whether they show three rows or a
| dozen. Lazy loading already throws outside production (Model::shouldBeStrict), so this guards the other ways a query
| per row creeps in: a query in a loop in a controller, a service, a presenter or a policy check per row.
*/

const P15_LIST_PAGES = ['/students', '/finance/invoices', '/finance/payments', '/inventory/items', '/audit'];

function p15QueryCounts($test): array
{
    $counts = [];

    foreach (P15_LIST_PAGES as $page) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $test->get(BRIGHT_SCHOOL.$page)->assertOk();
        $counts[$page] = count(DB::getQueryLog());
        DB::disableQueryLog();
    }

    return $counts;
}

it('runs the same number of queries on the busiest list pages with three rows or a dozen', function () {
    $f = financeSchools();
    $bright = $f['bright'];
    $owner = $f['owner'];
    feeStructure($bright, $owner, $f['tuition'], $f['brightYear']);
    billTerm($bright, $owner, $f['brightTerms'][2]);
    payFees($bright, $owner, $f['ama'], '100.00');
    inventoryItem($bright, $owner);

    $this->actingAs($owner);
    p15QueryCounts($this); // the first request fills the per-process caches (permissions, settings)
    $few = p15QueryCounts($this);

    foreach (range(1, 9) as $i) {
        $student = enrolStudent($bright, $owner, $f['basic1'], $f['brightYear'], "Pupil{$i}", 'Scale', $f[$i % 2 ? 'streamA' : 'streamB']);
        billTerm($bright, $owner, $f['brightTerms'][2], ['student_ids' => [$student->public_id]]);
        payFees($bright, $owner, $student, '50.00');
        inventoryItem($bright, $owner, ['name' => "Ruler {$i}", 'sku' => "RUL-{$i}"]);
    }

    $rows = inSchool($bright, fn () => [
        'students' => Student::query()->count(),
        'invoices' => FeeInvoice::query()->count(),
        'payments' => FeePayment::query()->count(),
        'items' => InventoryItem::query()->count(),
    ]);
    expect($rows['students'])->toBeGreaterThanOrEqual(12)
        ->and($rows['invoices'])->toBeGreaterThanOrEqual(12)
        ->and($rows['payments'])->toBe(10)
        ->and($rows['items'])->toBe(10);

    expect(p15QueryCounts($this))->toBe($few);
});
