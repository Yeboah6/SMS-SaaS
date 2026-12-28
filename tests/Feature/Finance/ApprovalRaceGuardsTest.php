<?php

use App\Enums\Finance\ApprovalStatus;
use App\Enums\Finance\ExpenseStatus;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Finance\Discount;
use App\Models\Finance\Expense;
use App\Services\Finance\ExpenseService;
use App\Services\Finance\ReductionService;
use Illuminate\Validation\ValidationException;

/*
| Phase 15 (issues P15-07 and P15-08): editing, voiding and revoking re-read the record under the row lock that approval
| decisions take. A request works from the copy its page loaded; these tests act from a copy loaded before someone else
| decided, which is the state two requests at the same moment produce. Before the fix, independent-process races in
| tests/Concurrency showed an approved expense changed from 420.00 to 999.00 by its recorder, an approved 10% discount
| changed to 50%, and one discount revoked eight times.
*/

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    $this->head = schoolManager($this->bright, SchoolRole::Headteacher);
    $this->accountant = schoolManager($this->bright, SchoolRole::Accountant);
    $this->reductions = app(ReductionService::class);
    $this->expenses = app(ExpenseService::class);
    $this->utilities = inSchool($this->bright, fn () => $this->expenses->saveCategory($this->owner, ['name' => 'Utilities', 'status' => 'active']));
});

function p15Discount($test, string $value = '10'): Discount
{
    return inSchool($test->bright, fn () => $test->reductions->createDiscount($test->accountant, [
        'name' => 'Staff child', 'discount_type' => 'percentage', 'value' => $value, 'target' => 'student', 'student_id' => $test->f['ama']->public_id,
        'school_class_id' => null, 'fee_category_id' => null, 'academic_year_id' => $test->f['brightYear']->id, 'academic_term_id' => null, 'reason' => 'Parent teaches here',
    ]));
}

function p15Expense($test, string $amount = '420.00'): Expense
{
    return inSchool($test->bright, fn () => $test->expenses->create($test->accountant, [
        'expense_category_id' => $test->utilities->id, 'description' => 'Electricity', 'amount' => $amount, 'expense_date' => '2027-01-10',
    ]));
}

function p15Audits($test, string $action): int
{
    return inSchool($test->bright, fn () => SchoolAuditLog::query()->where('action', $action)->count());
}

it('refuses an expense edit made from a copy loaded before the expense was approved', function () {
    $stale = p15Expense($this);
    inSchool($this->bright, fn () => $this->expenses->approve($this->owner, Expense::query()->findOrFail($stale->id), 'Matches the bill'));

    expect(fn () => inSchool($this->bright, fn () => $this->expenses->update($this->accountant, $stale, [
        'expense_category_id' => $this->utilities->id, 'description' => 'Electricity', 'amount' => '999.00', 'expense_date' => '2027-01-10',
    ])))->toThrow(ValidationException::class, 'Only an expense awaiting approval can be changed.');

    $expense = inSchool($this->bright, fn () => $stale->fresh());
    expect($expense->status)->toBe(ExpenseStatus::Approved)
        ->and((string) $expense->amount)->toBe('420.00')
        ->and(p15Audits($this, 'finance.expense.updated'))->toBe(0);
});

it('still lets a pending expense be edited, and the approval records the edited amount', function () {
    $expense = p15Expense($this);

    $edited = inSchool($this->bright, fn () => $this->expenses->update($this->accountant, $expense, [
        'expense_category_id' => $this->utilities->id, 'description' => 'Electricity (January)', 'amount' => '450.00', 'expense_date' => '2027-01-10',
    ]));

    expect((string) $edited->amount)->toBe('450.00')
        ->and($edited->description)->toBe('Electricity (January)')
        ->and(p15Audits($this, 'finance.expense.updated'))->toBe(1);
    expect(inSchool($this->bright, fn () => $this->expenses->approve($this->owner, $edited)->status))->toBe(ExpenseStatus::Approved);
    expect(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'finance.expense.approved')->sole()->metadata['amount']))->toBe('450.00');
});

it('voids an approved expense once, even from a copy loaded before someone else voided it', function () {
    $expense = p15Expense($this);
    inSchool($this->bright, fn () => $this->expenses->approve($this->owner, $expense));
    [$first, $stale] = inSchool($this->bright, fn () => [Expense::query()->findOrFail($expense->id), Expense::query()->findOrFail($expense->id)]);

    expect(inSchool($this->bright, fn () => $this->expenses->void($this->owner, $first, 'Paid twice by mistake')->status))->toBe(ExpenseStatus::Void);
    expect(fn () => inSchool($this->bright, fn () => $this->expenses->void($this->head, $stale, 'Voided again')))
        ->toThrow(ValidationException::class, 'Only an approved expense can be voided.');

    $expense = inSchool($this->bright, fn () => $expense->fresh());
    expect($expense->void_reason)->toBe('Paid twice by mistake')
        ->and($expense->voided_by)->toBe($this->owner->id)
        ->and(p15Audits($this, 'finance.expense.voided'))->toBe(1);
});

it('refuses a discount edit made from a copy loaded before the discount was approved', function () {
    $stale = p15Discount($this);
    inSchool($this->bright, fn () => $this->reductions->approve($this->owner, Discount::query()->findOrFail($stale->id), 'Agreed'));

    expect(fn () => inSchool($this->bright, fn () => $this->reductions->updateDiscount($this->accountant, $stale, [
        'name' => 'Staff child', 'discount_type' => 'percentage', 'value' => '50', 'target' => 'student', 'student_id' => $this->f['ama']->public_id,
        'school_class_id' => null, 'fee_category_id' => null, 'academic_year_id' => $this->f['brightYear']->id, 'academic_term_id' => null, 'reason' => 'Parent teaches here',
    ])))->toThrow(ValidationException::class, 'This request has already been decided.');

    $discount = inSchool($this->bright, fn () => $stale->fresh());
    expect($discount->status)->toBe(ApprovalStatus::Approved)
        ->and((string) $discount->value)->toBe('10.00')
        ->and(p15Audits($this, 'finance.discount.updated'))->toBe(0);
});

it('still lets a pending discount be edited', function () {
    $discount = inSchool($this->bright, fn () => $this->reductions->updateDiscount($this->accountant, p15Discount($this), [
        'name' => 'Staff child', 'discount_type' => 'percentage', 'value' => '15', 'target' => 'student', 'student_id' => $this->f['ama']->public_id,
        'school_class_id' => null, 'fee_category_id' => null, 'academic_year_id' => $this->f['brightYear']->id, 'academic_term_id' => null, 'reason' => 'Parent teaches here',
    ]));

    expect((string) $discount->value)->toBe('15.00')
        ->and($discount->status)->toBe(ApprovalStatus::Pending)
        ->and(p15Audits($this, 'finance.discount.updated'))->toBe(1);
});

it('revokes an approved discount once, even from a copy loaded before someone else revoked it', function () {
    $discount = p15Discount($this);
    inSchool($this->bright, fn () => $this->reductions->approve($this->owner, $discount, 'Approved'));
    [$first, $stale] = inSchool($this->bright, fn () => [Discount::query()->findOrFail($discount->id), Discount::query()->findOrFail($discount->id)]);

    inSchool($this->bright, fn () => $this->reductions->revoke($this->owner, $first, 'Parent left the school'));
    expect($first->status)->toBe(ApprovalStatus::Revoked);

    expect(fn () => inSchool($this->bright, fn () => $this->reductions->revoke($this->head, $stale, 'Revoked again')))
        ->toThrow(ValidationException::class, 'Only an approved reduction can be revoked.');

    $discount = inSchool($this->bright, fn () => $discount->fresh());
    expect($discount->status)->toBe(ApprovalStatus::Revoked)
        ->and($discount->decided_by)->toBe($this->owner->id)
        ->and($discount->decision_note)->toBe('Parent left the school')
        ->and(p15Audits($this, 'finance.discount.revoked'))->toBe(1);
});

it('still refuses to revoke a reduction that was never approved', function () {
    $pending = p15Discount($this);

    expect(fn () => inSchool($this->bright, fn () => $this->reductions->revoke($this->owner, $pending, 'Not needed')))
        ->toThrow(ValidationException::class, 'Only an approved reduction can be revoked.');
    expect(inSchool($this->bright, fn () => $pending->fresh()->status))->toBe(ApprovalStatus::Pending);
});
