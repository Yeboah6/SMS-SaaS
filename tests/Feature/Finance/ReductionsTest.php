<?php

use App\Enums\Finance\ApprovalStatus;
use App\Enums\Finance\FeeInvoiceItemKind;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Finance\Discount;
use App\Models\Finance\FeeInvoiceItem;
use App\Models\Finance\Scholarship;
use App\Models\Finance\StudentScholarship;
use App\Services\Finance\ReductionService;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Discounts (fixed or percentage, for a student or a class) and scholarships (awarded per student for a period):
| dual approval, applied only to invoices generated after approval, never below zero, audited.
*/

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    $this->accountant = schoolManager($this->bright, SchoolRole::Accountant);
    // Phase 11.1: a second approver, because nobody approves a request they made (the proprietor included).
    $this->head = schoolManager($this->bright, SchoolRole::Headteacher);
    $this->year = $this->f['brightYear'];
    $this->terms = $this->f['brightTerms'];
    $this->reductions = app(ReductionService::class);
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->year);
    $this->feeding = feeStructure($this->bright, $this->owner, feeCategory($this->bright, $this->owner, 'Feeding'), $this->year, ['name' => 'Feeding', 'amount' => '300.00']);
});

function discountData($test, array $overrides = []): array
{
    return $overrides + [
        'name' => 'Staff child', 'discount_type' => 'percentage', 'value' => '10', 'target' => 'student', 'student_id' => $test->f['ama']->public_id,
        'school_class_id' => null, 'fee_category_id' => null, 'academic_year_id' => $test->year->id, 'academic_term_id' => null, 'reason' => 'Parent teaches at the school',
    ];
}

function reductionLines($test, $student): array
{
    return inSchool($test->bright, fn () => FeeInvoiceItem::query()->whereHas('invoice', fn ($q) => $q->where('student_id', $student->id))
        ->whereIn('kind', [FeeInvoiceItemKind::Discount->value, FeeInvoiceItemKind::Scholarship->value])->orderBy('id')->pluck('amount')->map(fn ($a) => (string) $a)->all());
}

it('applies a discount only after someone other than the requester approves it', function () {
    $this->actingAs($this->accountant)->post(BRIGHT_SCHOOL.'/finance/discounts', discountData($this))->assertSessionHasNoErrors();
    $discount = inSchool($this->bright, fn () => Discount::query()->sole());

    expect($discount->status)->toBe(ApprovalStatus::Pending);

    // The accountant may record discounts but not approve them; the requester can never approve their own.
    $this->actingAs($this->accountant)->post(BRIGHT_SCHOOL."/finance/discounts/{$discount->public_id}/approve")->assertForbidden();
    billTerm($this->bright, $this->owner, $this->terms[2], ['student_ids' => [$this->f['ama']->public_id]]);
    expect(reductionLines($this, $this->f['ama']))->toBe([]);

    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/discounts/{$discount->public_id}/approve", ['note' => 'Confirmed with HR'])->assertSessionHasNoErrors();
    billTerm($this->bright, $this->owner, $this->terms[3], ['student_ids' => [$this->f['ama']->public_id]]);

    // 10% of tuition (500) and of feeding (300).
    expect(reductionLines($this, $this->f['ama']))->toBe(['-50.00', '-30.00'])
        ->and((string) invoiceOf($this->bright, $this->f['ama'])->total)->toBe('720.00')
        ->and($discount->refresh()->decided_by)->toBe($this->owner->id)
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->whereIn('action', ['finance.discount.requested', 'finance.discount.approved'])->count()))->toBe(2);

    // Whoever asked for a discount can never decide on it, even if they hold approval rights.
    $own = inSchool($this->bright, fn () => $this->reductions->createDiscount($this->accountant, discountData($this, ['name' => 'Second'])));
    inSchool($this->bright, fn () => $own->forceFill(['requested_by' => $this->owner->id])->save());
    expect(fn () => inSchool($this->bright, fn () => $this->reductions->approve($this->owner, $own->fresh())))
        ->toThrow(ValidationException::class, 'Someone else must decide on a request you made.');
});

// Phase 11.1: an approver's own discount is no longer approved when recorded; it waits for another approver.
it('keeps an approver\'s own discount pending until another approver approves it, and applies a class discount to that class only', function () {
    $discount = inSchool($this->bright, fn () => $this->reductions->createDiscount($this->owner, discountData($this, [
        'name' => 'Basic 2 bursary', 'discount_type' => 'fixed', 'value' => '100.00', 'target' => 'class', 'student_id' => null,
        'school_class_id' => $this->f['basic2']->id, 'fee_category_id' => $this->f['tuition']->id,
    ])));

    expect($discount->status)->toBe(ApprovalStatus::Pending);
    inSchool($this->bright, fn () => $this->reductions->approve($this->head, $discount));
    billTerm($this->bright, $this->owner, $this->terms[2]);

    expect(inSchool($this->bright, fn () => Discount::query()->sole()->status))->toBe(ApprovalStatus::Approved)
        ->and(reductionLines($this, $this->f['yaw']))->toBe(['-100.00'])
        ->and(reductionLines($this, $this->f['ama']))->toBe([])
        ->and((string) invoiceOf($this->bright, $this->f['yaw'])->total)->toBe('700.00');
});

it('never reduces a fee below zero and takes a fixed discount once per invoice', function () {
    inSchool($this->bright, function () {
        // Phase 11.1: recorded by the proprietor, approved by the headteacher.
        $this->reductions->approve($this->head, $this->reductions->createDiscount($this->owner, discountData($this, ['name' => 'Big', 'discount_type' => 'fixed', 'value' => '650.00'])));
        $this->reductions->approve($this->head, $this->reductions->createDiscount($this->owner, discountData($this, ['name' => 'Also', 'discount_type' => 'percentage', 'value' => '100'])));
    });

    expect(fn () => inSchool($this->bright, fn () => $this->reductions->createDiscount($this->owner, discountData($this, ['value' => '100.01']))))
        ->toThrow(ValidationException::class);

    billTerm($this->bright, $this->owner, $this->terms[2], ['student_ids' => [$this->f['ama']->public_id]]);
    $invoice = invoiceOf($this->bright, $this->f['ama']);

    // 650 fixed spread over tuition (500) and feeding (150 of 300); then 100% of what is left of feeding (150).
    expect(reductionLines($this, $this->f['ama']))->toBe(['-500.00', '-150.00', '-150.00'])
        ->and((string) $invoice->total)->toBe('0.00')
        ->and((string) $invoice->reductions_total)->toBe('800.00');
});

it('awards scholarships per student for an effective period with approval', function () {
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/scholarships', [
        'name' => 'Academic excellence', 'sponsor' => 'Old Students Association', 'coverage_type' => 'percentage', 'value' => '50',
        'fee_category_id' => $this->f['tuition']->id, 'status' => 'active',
    ])->assertSessionHasNoErrors();
    $scholarship = inSchool($this->bright, fn () => Scholarship::query()->sole());

    // Term 3 only, recorded by the accountant (pending), approved by the proprietor.
    $this->actingAs($this->accountant)->post(BRIGHT_SCHOOL."/finance/scholarships/{$scholarship->public_id}/awards", [
        'student_id' => $this->f['kofi']->public_id, 'academic_year_id' => $this->year->id, 'academic_term_id' => $this->terms[3]->id, 'reason' => 'Top of the class in term 1',
    ])->assertSessionHasNoErrors();
    $award = inSchool($this->bright, fn () => StudentScholarship::query()->sole());
    $this->actingAs($this->accountant)->post(BRIGHT_SCHOOL."/finance/scholarships/awards/{$award->public_id}/approve")->assertForbidden();
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/scholarships/awards/{$award->public_id}/approve")->assertSessionHasNoErrors();

    billTerm($this->bright, $this->owner, $this->terms[2], ['student_ids' => [$this->f['kofi']->public_id]]);
    expect(reductionLines($this, $this->f['kofi']))->toBe([]);
    billTerm($this->bright, $this->owner, $this->terms[3], ['student_ids' => [$this->f['kofi']->public_id]]);
    expect(reductionLines($this, $this->f['kofi']))->toBe(['-250.00']);

    // Revoking stops it for later invoices; issued invoices keep it.
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/scholarships/awards/{$award->public_id}/revoke", ['note' => 'Left the scheme'])->assertSessionHasNoErrors();
    expect($award->refresh()->status)->toBe(ApprovalStatus::Revoked)->and(reductionLines($this, $this->f['kofi']))->toBe(['-250.00']);

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/scholarships/{$scholarship->public_id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/finance/scholarships/show')->has('awards', 1)->where('awards.0.applied', 1));
});

it('needs a reason to reject and shows discounts only to those who record or approve them', function () {
    $discount = inSchool($this->bright, fn () => $this->reductions->createDiscount($this->accountant, discountData($this)));

    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/discounts/{$discount->public_id}/reject", ['note' => ''])->assertSessionHasErrors('note');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/discounts/{$discount->public_id}/reject", ['note' => 'Not eligible this year'])->assertSessionHasNoErrors();
    expect($discount->refresh()->status)->toBe(ApprovalStatus::Rejected);

    $bursar = schoolManager($this->bright, SchoolRole::Bursar);
    $this->actingAs($bursar)->get(BRIGHT_SCHOOL.'/finance/discounts')->assertForbidden();
    $this->actingAs($this->accountant)->get(BRIGHT_SCHOOL.'/finance/discounts')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/finance/discounts/index')->has('discounts.data', 1));
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/discounts/{$discount->public_id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('discount.status', 'rejected')->where('can.decide', false));
});
