<?php

use App\Enums\Finance\ApprovalStatus;
use App\Enums\Finance\ExpenseStatus;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Finance\Discount;
use App\Models\Finance\Expense;
use App\Models\Finance\Scholarship;
use App\Models\Finance\StudentScholarship;
use App\Services\Finance\ExpenseService;
use App\Services\Finance\FinanceReports;
use App\Services\Finance\ReductionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 11.1: independent approval of discounts, scholarship awards and expenses. Whoever asked for a request (or changed
| it while it waited) never decides on it, whatever their role; nothing is approved automatically; decisions are
| audited with the requester and the approver.
*/

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    $this->head = schoolManager($this->bright, SchoolRole::Headteacher);
    $this->accountant = schoolManager($this->bright, SchoolRole::Accountant);
    $this->bursar = schoolManager($this->bright, SchoolRole::Bursar);
    $this->reductions = app(ReductionService::class);
    $this->expenses = app(ExpenseService::class);
    $this->utilities = inSchool($this->bright, fn () => $this->expenses->saveCategory($this->owner, ['name' => 'Utilities', 'status' => 'active']));
    $this->scholarship = inSchool($this->bright, fn () => $this->reductions->saveScholarship($this->owner, [
        'name' => 'Academic excellence', 'coverage_type' => 'percentage', 'value' => '50', 'fee_category_id' => null, 'status' => 'active',
    ]));
});

function independentDiscount($test, $actor, array $overrides = []): Discount
{
    return inSchool($test->bright, fn () => $test->reductions->createDiscount($actor, $overrides + [
        'name' => 'Staff child', 'discount_type' => 'percentage', 'value' => '10', 'target' => 'student', 'student_id' => $test->f['ama']->public_id,
        'school_class_id' => null, 'fee_category_id' => null, 'academic_year_id' => $test->f['brightYear']->id, 'academic_term_id' => null, 'reason' => 'Parent teaches here',
    ]));
}

function independentAward($test, $actor): StudentScholarship
{
    return inSchool($test->bright, fn () => $test->reductions->award($actor, $test->scholarship, [
        'student_id' => $test->f['kofi']->public_id, 'academic_year_id' => $test->f['brightYear']->id, 'academic_term_id' => null, 'reason' => 'Top of the class',
    ]));
}

function independentExpense($test, $actor, array $overrides = []): Expense
{
    return inSchool($test->bright, fn () => $test->expenses->create($actor, $overrides + [
        'expense_category_id' => $test->utilities->id, 'description' => 'Electricity', 'amount' => '420.00', 'expense_date' => '2027-01-10',
    ]));
}

it('never approves a request when it is recorded, even by the proprietor or the headteacher', function () {
    foreach ([$this->owner, $this->head] as $leader) {
        expect(independentDiscount($this, $leader, ['name' => 'By '.$leader->id])->status)->toBe(ApprovalStatus::Pending)
            ->and(independentExpense($this, $leader)->status)->toBe(ExpenseStatus::Pending);
    }

    expect(independentAward($this, $this->owner)->status)->toBe(ApprovalStatus::Pending)
        ->and(inSchool($this->bright, fn () => Discount::query()->whereNotNull('decided_by')->count()))->toBe(0)
        ->and(inSchool($this->bright, fn () => Expense::query()->whereNotNull('decided_by')->count()))->toBe(0)
        // Pending expenses count nowhere.
        ->and(inSchool($this->bright, fn () => app(FinanceReports::class)->approvedExpenses(null, null)->amount()))->toBe('0.00')
        // The audit no longer carries a self-approval flag; it names the requester.
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'finance.expense.recorded')->orderBy('id')->first()->metadata))
        ->toMatchArray(['status' => 'pending', 'recorded_by' => $this->owner->id])->not->toHaveKey('self_approved');
});

it('refuses the requester\'s own approval of a discount, an award and an expense, over HTTP and in the services', function () {
    $discount = independentDiscount($this, $this->owner);
    $award = independentAward($this, $this->owner);
    $expense = independentExpense($this, $this->owner);

    // Proprietor, over HTTP: refused with a reason, nothing changes.
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/discounts/{$discount->public_id}/approve")->assertSessionHasErrors(['note' => 'Someone else must decide on a request you made.']);
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/scholarships/awards/{$award->public_id}/approve")->assertSessionHasErrors('note');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/expenses/{$expense->public_id}/approve")->assertSessionHasErrors(['note' => 'Someone else must approve an expense you recorded.']);
    // Rejecting one's own request is a decision too.
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/expenses/{$expense->public_id}/reject", ['note' => 'Changed my mind'])->assertSessionHasErrors('note');

    // Directly through the services.
    expect(fn () => inSchool($this->bright, fn () => $this->reductions->approve($this->owner, $discount)))->toThrow(ValidationException::class, 'Someone else must decide')
        ->and(fn () => inSchool($this->bright, fn () => $this->reductions->approve($this->owner, $award)))->toThrow(ValidationException::class, 'Someone else must decide')
        ->and(fn () => inSchool($this->bright, fn () => $this->expenses->approve($this->owner, $expense)))->toThrow(ValidationException::class, 'Someone else must approve');

    expect($discount->refresh()->status)->toBe(ApprovalStatus::Pending)->and($discount->decided_by)->toBeNull()
        ->and($award->refresh()->status)->toBe(ApprovalStatus::Pending)
        ->and($expense->refresh()->status)->toBe(ExpenseStatus::Pending);

    // The page says why and offers no decision.
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/expenses/{$expense->public_id}")
        ->assertInertia(fn (Assert $page) => $page->where('can.decide', false)->where('independence', 'requested'));
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/discounts/{$discount->public_id}")
        ->assertInertia(fn (Assert $page) => $page->where('can.decide', false)->where('independence', 'requested'));
});

it('refuses the headteacher\'s own approval and lets the proprietor decide instead', function () {
    $discount = independentDiscount($this, $this->head);
    $award = independentAward($this, $this->head);
    $expense = independentExpense($this, $this->head);

    expect(fn () => inSchool($this->bright, fn () => $this->reductions->approve($this->head, $discount)))->toThrow(ValidationException::class)
        ->and(fn () => inSchool($this->bright, fn () => $this->reductions->approve($this->head, $award)))->toThrow(ValidationException::class)
        ->and(fn () => inSchool($this->bright, fn () => $this->expenses->approve($this->head, $expense)))->toThrow(ValidationException::class);

    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/discounts/{$discount->public_id}/approve", ['note' => 'Checked'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/scholarships/awards/{$award->public_id}/approve")->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/expenses/{$expense->public_id}/approve", ['note' => 'Against the bill'])->assertSessionHasNoErrors();

    expect($discount->refresh()->status)->toBe(ApprovalStatus::Approved)->and($discount->decided_by)->toBe($this->owner->id)
        ->and($award->refresh()->status)->toBe(ApprovalStatus::Approved)->and($award->decided_by)->toBe($this->owner->id)
        ->and($expense->refresh()->status)->toBe(ExpenseStatus::Approved)->and($expense->decided_by)->toBe($this->owner->id)
        ->and(inSchool($this->bright, fn () => app(FinanceReports::class)->approvedExpenses(null, null)->amount()))->toBe('420.00');
});

it('keeps a request pending when its requester is the only approver', function () {
    // Royal Academy has a single person who may approve: its proprietor. Their own expense waits; nothing approves it.
    $royal = $this->f['royal'];
    $owner = $this->f['royalOwner'];
    $expense = inSchool($royal, function () use ($owner) {
        $category = $this->expenses->saveCategory($owner, ['name' => 'Repairs', 'status' => 'active']);

        return $this->expenses->create($owner, ['expense_category_id' => $category->id, 'description' => 'Door lock', 'amount' => '75.00', 'expense_date' => '2027-01-10']);
    });

    expect(fn () => inSchool($royal, fn () => $this->expenses->approve($owner, $expense)))->toThrow(ValidationException::class, 'Someone else must approve');
    $this->travel(2)->days();

    expect(inSchool($royal, fn () => $expense->refresh()->status))->toBe(ExpenseStatus::Pending)
        ->and(inSchool($royal, fn () => app(FinanceReports::class)->approvedExpenses(null, null)->amount()))->toBe('0.00');
    $this->actingAs($owner)->get(ROYAL_SCHOOL."/finance/expenses/{$expense->public_id}")
        ->assertInertia(fn (Assert $page) => $page->where('expense.status', 'pending')->where('can.decide', false)->where('independence', 'requested'));
});

it('stops anyone who changed a pending request from deciding on it', function () {
    $discount = independentDiscount($this, $this->accountant);
    $expense = independentExpense($this, $this->bursar);

    // The headteacher edits both requests (for example raising the amounts), then tries to approve them.
    inSchool($this->bright, function () use ($discount, $expense) {
        $this->reductions->updateDiscount($this->head, $discount, [
            'name' => 'Staff child', 'discount_type' => 'percentage', 'value' => '50', 'target' => 'student', 'student_id' => $this->f['ama']->public_id,
            'school_class_id' => null, 'fee_category_id' => null, 'academic_year_id' => $this->f['brightYear']->id, 'academic_term_id' => null, 'reason' => 'Parent teaches here',
        ]);
        $this->expenses->update($this->head, $expense, ['expense_category_id' => $this->utilities->id, 'description' => 'Electricity', 'amount' => '900.00', 'expense_date' => '2027-01-10']);
    });

    expect(fn () => inSchool($this->bright, fn () => $this->reductions->approve($this->head, $discount)))->toThrow(ValidationException::class, 'You changed this request')
        ->and(fn () => inSchool($this->bright, fn () => $this->expenses->approve($this->head, $expense)))->toThrow(ValidationException::class, 'You changed this expense');
    $this->actingAs($this->head)->get(BRIGHT_SCHOOL."/finance/expenses/{$expense->public_id}")
        ->assertInertia(fn (Assert $page) => $page->where('can.decide', false)->where('independence', 'changed'));

    // The proprietor, who neither asked for nor changed them, can decide.
    inSchool($this->bright, fn () => $this->reductions->approve($this->owner, $discount));
    inSchool($this->bright, fn () => $this->expenses->approve($this->owner, $expense));
    expect($discount->refresh()->status)->toBe(ApprovalStatus::Approved)->and($expense->refresh()->status)->toBe(ExpenseStatus::Approved);
});

it('lets only holders of the approval permission decide, and only in their own school', function () {
    $discount = independentDiscount($this, $this->accountant);
    $award = independentAward($this, $this->accountant);
    $expense = independentExpense($this, $this->bursar);
    $teacher = schoolManager($this->bright, SchoolRole::Teacher);

    foreach ([$this->accountant, $this->bursar, $teacher] as $user) {
        $this->actingAs($user)->post(BRIGHT_SCHOOL."/finance/discounts/{$discount->public_id}/approve")->assertForbidden();
        $this->actingAs($user)->post(BRIGHT_SCHOOL."/finance/scholarships/awards/{$award->public_id}/approve")->assertForbidden();
        $this->actingAs($user)->post(BRIGHT_SCHOOL."/finance/expenses/{$expense->public_id}/approve")->assertForbidden();
    }

    expect(fn () => inSchool($this->bright, fn () => $this->reductions->approve($this->bursar, $discount)))->toThrow(AuthorizationException::class)
        ->and(fn () => inSchool($this->bright, fn () => $this->expenses->approve($this->accountant, $expense)))->toThrow(AuthorizationException::class);

    // Another school's proprietor cannot even find them.
    $this->actingAs($this->f['royalOwner'])->post(ROYAL_SCHOOL."/finance/discounts/{$discount->public_id}/approve")->assertNotFound();
    $this->actingAs($this->f['royalOwner'])->post(ROYAL_SCHOOL."/finance/expenses/{$expense->public_id}/approve")->assertNotFound();

    expect($discount->refresh()->status)->toBe(ApprovalStatus::Pending)
        ->and($award->refresh()->status)->toBe(ApprovalStatus::Pending)
        ->and($expense->refresh()->status)->toBe(ExpenseStatus::Pending);
});

it('keeps rejected requests rejected and decided requests closed', function () {
    $discount = independentDiscount($this, $this->accountant);
    $expense = independentExpense($this, $this->bursar);

    $this->actingAs($this->head)->post(BRIGHT_SCHOOL."/finance/discounts/{$discount->public_id}/reject", ['note' => 'Not eligible'])->assertSessionHasNoErrors();
    $this->actingAs($this->head)->post(BRIGHT_SCHOOL."/finance/expenses/{$expense->public_id}/reject", ['note' => 'Duplicate bill'])->assertSessionHasNoErrors();

    // A later approval by anyone is refused and changes nothing.
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/discounts/{$discount->public_id}/approve")->assertSessionHasErrors(['note' => 'This request has already been decided.']);
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/expenses/{$expense->public_id}/approve")->assertSessionHasErrors(['note' => 'This expense has already been decided.']);

    expect($discount->refresh()->status)->toBe(ApprovalStatus::Rejected)->and($discount->decided_by)->toBe($this->head->id)->and($discount->decision_note)->toBe('Not eligible')
        ->and($expense->refresh()->status)->toBe(ExpenseStatus::Rejected)->and($expense->decided_by)->toBe($this->head->id)
        ->and(inSchool($this->bright, fn () => app(FinanceReports::class)->approvedExpenses(null, null)->amount()))->toBe('0.00');
});

it('records the requester, the approver, the decision, its time and the reasons in the audit log', function () {
    $discount = independentDiscount($this, $this->accountant);
    $award = independentAward($this, $this->accountant);
    $expense = independentExpense($this, $this->bursar);

    inSchool($this->bright, function () use ($discount, $award, $expense) {
        $this->reductions->approve($this->head, $discount, 'Confirmed with HR');
        $this->reductions->reject($this->owner, $award, 'Results not yet published');
        $this->expenses->approve($this->owner, $expense, 'Matches the ECG bill');
    });
    $entry = fn (string $action) => inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', $action)->sole());

    $approved = $entry('finance.discount.approved');
    expect($approved->user_id)->toBe($this->head->id)
        ->and($approved->metadata)->toMatchArray([
            'decision' => 'approved', 'requested_by' => $this->accountant->id, 'decided_by' => $this->head->id,
            'note' => 'Confirmed with HR', 'request_reason' => 'Parent teaches here', 'decided_at' => $discount->refresh()->decided_at->toIso8601String(),
        ]);

    expect($entry('finance.scholarship_award.rejected')->metadata)->toMatchArray([
        'decision' => 'rejected', 'requested_by' => $this->accountant->id, 'decided_by' => $this->owner->id, 'note' => 'Results not yet published', 'request_reason' => 'Top of the class',
    ]);

    expect($entry('finance.expense.approved')->user_id)->toBe($this->owner->id)
        ->and($entry('finance.expense.approved')->metadata)->toMatchArray([
            'decision' => 'approved', 'recorded_by' => $this->bursar->id, 'decided_by' => $this->owner->id, 'amount' => '420.00', 'note' => 'Matches the ECG bill',
        ])
        ->and($entry('finance.discount.requested')->metadata)->toMatchArray(['requested_by' => $this->accountant->id, 'status' => 'pending', 'reason' => 'Parent teaches here']);
});

it('fixes what a scholarship covers once it has pending or approved awards', function () {
    $award = independentAward($this, $this->accountant);
    $edit = fn (array $changes) => inSchool($this->bright, fn () => $this->reductions->saveScholarship($this->owner, $changes + [
        'name' => 'Academic excellence', 'coverage_type' => 'percentage', 'value' => '50', 'fee_category_id' => null, 'status' => 'active',
    ], $this->scholarship->fresh()));

    // Raising the cover would change what the award gives without a new approval.
    expect(fn () => $edit(['value' => '100']))->toThrow(ValidationException::class, 'its coverage cannot change');

    // Other details can still change.
    $edit(['name' => 'Academic excellence award', 'sponsor' => 'Old Students']);
    expect($this->scholarship->fresh()->sponsor)->toBe('Old Students');

    // Once the award is rejected, the cover can change again.
    inSchool($this->bright, fn () => $this->reductions->reject($this->owner, $award, 'Not eligible'));
    $edit(['value' => '100']);
    expect((string) $this->scholarship->fresh()->value)->toBe('100.00')
        ->and(inSchool($this->bright, fn () => Scholarship::query()->count()))->toBe(1);
});
