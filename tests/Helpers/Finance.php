<?php

use App\Enums\Finance\FeePaymentSource;
use App\Enums\Finance\PaymentMethodType;
use App\Enums\SchoolRole;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Finance\FeeCategory;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\Finance\FeeStructure;
use App\Models\Finance\SchoolPaymentMethod;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\People\Student;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Finance\FeeInvoiceService;
use App\Services\Finance\FeePaymentService;
use App\Services\Finance\FeeSetupService;
use App\Services\Finance\FinanceSettings;
use App\Services\Finance\PaymentMethodService;
use App\Services\Inventory\InventoryCatalogueService;
use App\Services\Inventory\PurchaseService;
use App\Support\Money;
use Illuminate\Support\Collection;

/*
 * School finance and inventory fixtures (Phase 11). Both schools are subscribed so each can enrol students; every
 * record is created through the real services, so the fixtures obey the same rules as the application.
 */

/**
 * Two schools on Friday 15 January 2027 (term 2 of 2026/2027 active). Bright Future has Basic 1 (streams A and B)
 * with Ama and Kofi, Basic 2 with Yaw, and a Tuition fee category; Royal Academy has Basic 1 with Esi.
 *
 * @return array<string, mixed>
 */
function financeSchools(): array
{
    $f = peopleSchools(50, royalSubscribed: true);
    inPlatform(fn () => AcademicYear::query()->where('name', '2025/2026')->update(['start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'closed']));

    foreach (['bright', 'royal'] as $key) {
        $f[$key.'Terms'] = makeTerms($f[$key], $f[$key.'Year']);
    }

    $f['owner'] = schoolManager($f['bright'], SchoolRole::Proprietor);
    $f['royalOwner'] = schoolManager($f['royal'], SchoolRole::Proprietor);
    $f['basic1'] = classAt($f['bright'], 'Basic 1', 1, ['A', 'B']);
    $f['basic2'] = classAt($f['bright'], 'Basic 2', 2);
    $f['royalClass'] = classAt($f['royal'], 'Basic 1', 1);
    $streams = inSchool($f['bright'], fn () => $f['basic1']->streams()->orderBy('name')->get());
    $f['streamA'] = $streams[0];
    $f['streamB'] = $streams[1];
    $f['ama'] = enrolStudent($f['bright'], $f['owner'], $f['basic1'], $f['brightYear'], 'Ama', 'Mensah', $f['streamA']);
    $f['kofi'] = enrolStudent($f['bright'], $f['owner'], $f['basic1'], $f['brightYear'], 'Kofi', 'Asante', $f['streamB']);
    $f['yaw'] = enrolStudent($f['bright'], $f['owner'], $f['basic2'], $f['brightYear'], 'Yaw', 'Boateng');
    $f['esi'] = enrolStudent($f['royal'], $f['royalOwner'], $f['royalClass'], $f['royalYear'], 'Esi', 'Owusu');
    $f['tuition'] = feeCategory($f['bright'], $f['owner'], 'Tuition', 'TUI');
    $f['royalTuition'] = feeCategory($f['royal'], $f['royalOwner'], 'Tuition', 'TUI');

    return $f;
}

function feeCategory(School $school, User $actor, string $name, ?string $code = null): FeeCategory
{
    return inSchool($school, fn () => app(FeeSetupService::class)->saveCategory($actor, ['name' => $name, 'code' => $code, 'status' => 'active']));
}

/**
 * A fee structure, activated unless 'status' => 'draft' is given. Defaults: a mandatory termly fee of 500.00 for every
 * class, charged each term of the year, due 14 days after the invoice date.
 *
 * @param  array<string, mixed>  $overrides
 */
function feeStructure(School $school, User $actor, FeeCategory $category, AcademicYear $year, array $overrides = []): FeeStructure
{
    $activate = ($overrides['status'] ?? 'active') === 'active';
    unset($overrides['status']);

    return inSchool($school, function () use ($actor, $category, $year, $overrides, $activate) {
        $service = app(FeeSetupService::class);
        $structure = $service->createStructure($actor, $overrides + [
            'fee_category_id' => $category->id,
            'academic_year_id' => $year->id,
            'academic_term_id' => null,
            'name' => 'Tuition',
            'amount' => '500.00',
            'frequency' => 'termly',
            'is_mandatory' => true,
            'applies_to_all_classes' => true,
            'class_ids' => [],
            'due_days' => 14,
        ]);

        return $activate ? $service->activate($actor, $structure) : $structure;
    });
}

/**
 * Generates fee invoices for a term (all classes unless narrowed).
 *
 * @param  array<string, mixed>  $params
 * @return array{created: Collection<int, FeeInvoice>, skipped: int}
 */
function billTerm(School $school, User $actor, AcademicTerm $term, array $params = []): array
{
    return inSchool($school, fn () => app(FeeInvoiceService::class)->generate($actor, $params + ['academic_term_id' => $term->id, 'issue_date' => '2027-01-15']));
}

function invoiceOf(School $school, Student $student): FeeInvoice
{
    return inSchool($school, fn () => FeeInvoice::query()->where('student_id', $student->id)->latest('id')->firstOrFail());
}

function paymentMethod(School $school, PaymentMethodType $type = PaymentMethodType::Cash): SchoolPaymentMethod
{
    return inSchool($school, function () use ($type) {
        app(PaymentMethodService::class)->ensureDefaults();

        return SchoolPaymentMethod::query()->where('type', $type->value)->firstOrFail();
    });
}

/**
 * Records a counter payment (cash unless another method is given), oldest invoice first unless allocations are given.
 *
 * @param  array<int, array{invoice_id: string, amount: string}>  $allocations
 */
function payFees(School $school, User $actor, Student $student, string $amount, array $allocations = [], PaymentMethodType $type = PaymentMethodType::Cash, ?string $reference = null): FeePayment
{
    $method = paymentMethod($school, $type);

    return inSchool($school, fn () => app(FeePaymentService::class)->record($actor, [
        'student_id' => $student->public_id,
        'amount' => $amount,
        'payment_date' => '2027-01-15',
        'school_payment_method_id' => $method->id,
        'transaction_reference' => $reference ?? ($type === PaymentMethodType::Cash ? null : 'REF-'.uniqid()),
        'allocations' => $allocations,
    ]));
}

/**
 * Phase 11.1: an online fee payment as FeeCheckoutService records it once the provider has verified the transaction
 * (source online, the system online method, the provider transaction id as reference). The provider verification
 * itself is covered in OnlineFeePaymentsTest; these fixtures only need the payment it produces.
 */
function onlineFeePayment(School $school, Student $student, string $amount, string $providerReference = 'T-PSK-1001'): FeePayment
{
    return inSchool($school, fn () => app(FeePaymentService::class)->receive(
        null, $student, Money::of($amount, app(FinanceSettings::class)->currency()), app(PaymentMethodService::class)->onlineMethod(),
        $providerReference, [], FeePaymentSource::Online, '2027-01-15', null, 'Online payment',
    ));
}

/**
 * @param  array<string, mixed>  $policy
 */
function financePolicy(School $school, User $actor, array $policy): void
{
    inSchool($school, fn () => app(FinanceSettings::class)->updatePolicy($actor, $policy + ['allow_credit_sales' => false, 'default_due_days' => 14]));
}

/**
 * An inventory item (exercise books by default), optionally with opening stock recorded through the ledger.
 *
 * @param  array<string, mixed>  $overrides
 */
function inventoryItem(School $school, User $actor, array $overrides = []): InventoryItem
{
    return inSchool($school, function () use ($actor, $overrides) {
        $catalogue = app(InventoryCatalogueService::class);
        $catalogue->ensureDefaultCategories();
        $category = InventoryCategory::query()->where('name', 'Exercise books')->firstOrFail();

        return $catalogue->saveItem($actor, $overrides + [
            'inventory_category_id' => $category->id,
            'name' => 'Exercise book (40 leaves)',
            'sku' => 'EXB-40',
            'unit' => 'piece',
            'purchase_price' => '3.00',
            'selling_price' => '5.00',
            'minimum_stock' => 5,
            'reorder_level' => 10,
            'status' => 'active',
        ]);
    });
}

/** Buys and receives stock of an item at a unit cost (stock goes up only on receipt). */
function receiveStock(School $school, User $actor, InventoryItem $item, int $quantity, string $unitCost): void
{
    inSchool($school, function () use ($actor, $item, $quantity, $unitCost) {
        $service = app(PurchaseService::class);
        $purchase = $service->create($actor, [
            'purchase_date' => '2027-01-14',
            'items' => [['inventory_item_id' => $item->public_id, 'quantity' => $quantity, 'unit_cost' => $unitCost]],
        ]);
        $service->receive($actor, $purchase);
    });
}

function stockOf(School $school, InventoryItem $item): int
{
    return (int) inSchool($school, fn () => InventoryItem::query()->whereKey($item->id)->value('quantity_on_hand'));
}
