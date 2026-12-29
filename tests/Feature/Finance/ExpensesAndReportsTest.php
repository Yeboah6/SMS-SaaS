<?php

use App\Enums\Finance\ExpenseStatus;
use App\Enums\Finance\PaymentMethodType;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Finance\Expense;
use App\Models\Finance\ExpenseCategory;
use App\Models\Finance\FinanceAttachment;
use App\Services\Finance\ExpenseService;
use App\Services\Finance\FeePaymentService;
use App\Services\Finance\FinanceDashboard;
use App\Services\Finance\FinanceReports;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Expenses (dual approval, void with a reason, documents, filters) and the finance reports and dashboard, whose figures
| are worked out from the records created here and nothing else.
*/

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    $this->bursar = schoolManager($this->bright, SchoolRole::Bursar);
    // Phase 11.1: a second approver, because nobody approves an expense they recorded (the proprietor included).
    $this->head = schoolManager($this->bright, SchoolRole::Headteacher);
    $this->terms = $this->f['brightTerms'];
    $this->expenses = app(ExpenseService::class);
    $this->utilities = inSchool($this->bright, fn () => $this->expenses->saveCategory($this->owner, ['name' => 'Utilities', 'status' => 'active']));
    $this->repairs = inSchool($this->bright, fn () => $this->expenses->saveCategory($this->owner, ['name' => 'Repairs', 'status' => 'active']));
});

function expense($test, $actor, array $overrides = []): Expense
{
    return inSchool($test->bright, fn () => $test->expenses->create($actor, $overrides + [
        'expense_category_id' => $test->utilities->id, 'description' => 'Electricity for December', 'amount' => '420.00', 'expense_date' => '2027-01-10', 'payee' => 'ECG',
    ]));
}

/** Phase 11.1: an expense recorded by $actor and approved by the headteacher (nobody approves their own). */
function approvedExpense($test, $actor, array $overrides = []): Expense
{
    $expense = expense($test, $actor, $overrides);

    return inSchool($test->bright, fn () => $test->expenses->approve($test->head, $expense));
}

it('records expenses that count only once someone else approves them', function () {
    $this->actingAs($this->bursar)->post(BRIGHT_SCHOOL.'/finance/expenses', ['expense_category_id' => $this->utilities->id, 'description' => 'Water', 'amount' => '-5', 'expense_date' => '2027-01-10'])
        ->assertSessionHasErrors('amount');
    $this->actingAs($this->bursar)->post(BRIGHT_SCHOOL.'/finance/expenses', ['expense_category_id' => $this->utilities->id, 'description' => 'Water', 'amount' => '80.00', 'expense_date' => '2027-01-16'])
        ->assertSessionHasErrors('expense_date');

    $pending = expense($this, $this->bursar);
    expect($pending->status)->toBe(ExpenseStatus::Pending)
        ->and($pending->reference)->toStartWith('EXP-')
        ->and($pending->academic_term_id)->toBe($this->terms[2]->id)
        ->and($pending->recorded_by)->toBe($this->bursar->id)
        ->and(inSchool($this->bright, fn () => app(FinanceReports::class)->approvedExpenses(null, null)->amount()))->toBe('0.00');

    // The bursar cannot approve; the proprietor can.
    $this->actingAs($this->bursar)->post(BRIGHT_SCHOOL."/finance/expenses/{$pending->public_id}/approve")->assertForbidden();
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/expenses/{$pending->public_id}/approve", ['note' => 'Checked against the bill'])->assertSessionHasNoErrors();

    expect($pending->refresh()->status)->toBe(ExpenseStatus::Approved)
        ->and($pending->decided_by)->toBe($this->owner->id)
        ->and(inSchool($this->bright, fn () => app(FinanceReports::class)->approvedExpenses(null, null)->amount()))->toBe('420.00');

    // An approved expense cannot be edited, only voided with a reason; a void stays on record.
    expect(fn () => inSchool($this->bright, fn () => $this->expenses->update($this->bursar, $pending, ['expense_category_id' => $this->utilities->id, 'description' => 'x', 'amount' => '1.00', 'expense_date' => '2027-01-10'])))
        ->toThrow(ValidationException::class, 'Only an expense awaiting approval can be changed.');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/expenses/{$pending->public_id}/void", ['reason' => 'Paid by the PTA instead'])->assertSessionHasNoErrors();

    expect($pending->refresh()->status)->toBe(ExpenseStatus::Void)
        ->and($pending->void_reason)->toBe('Paid by the PTA instead')
        ->and(inSchool($this->bright, fn () => Expense::query()->count()))->toBe(1)
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'like', 'finance.expense.%')->orderBy('id')->pluck('action')->all()))
        ->toBe(['finance.expense.recorded', 'finance.expense.approved', 'finance.expense.voided']);
});

it('filters expenses by category, term, year and date range', function () {
    // Phase 11.1: the proprietor's own expenses are approved by the headteacher, not at once.
    $own = approvedExpense($this, $this->owner);
    approvedExpense($this, $this->owner, ['expense_category_id' => $this->repairs->id, 'description' => 'Roof repair', 'amount' => '1500.00', 'expense_date' => '2026-11-20']);
    expense($this, $this->bursar, ['description' => 'Generator fuel', 'amount' => '200.00', 'expense_date' => '2027-01-12']);

    expect($own->status)->toBe(ExpenseStatus::Approved)->and($own->decided_by)->toBe($this->head->id);
    $this->actingAs($this->owner);
    $list = fn (string $query) => $this->get(BRIGHT_SCHOOL.'/finance/expenses'.$query)->assertOk();

    $list("?category={$this->repairs->id}")->assertInertia(fn (Assert $page) => $page->has('expenses.data', 1)->where('approvedTotal', '1500.00'));
    $list("?term={$this->terms[2]->id}")->assertInertia(fn (Assert $page) => $page->has('expenses.data', 2)->where('approvedTotal', '420.00'));
    $list("?term={$this->terms[1]->id}")->assertInertia(fn (Assert $page) => $page->has('expenses.data', 1));
    $list("?year={$this->f['brightYear']->id}")->assertInertia(fn (Assert $page) => $page->has('expenses.data', 3)->where('approvedTotal', '1920.00'));
    $list('?from=2027-01-11&to=2027-01-31')->assertInertia(fn (Assert $page) => $page->has('expenses.data', 1)->where('expenses.data.0.status', 'pending'));
    $list('?status=pending')->assertInertia(fn (Assert $page) => $page->has('expenses.data', 1));
});

it('stores expense documents privately and lets only finance staff download them', function () {
    Storage::fake(config('tenancy.storage.disk'));
    $expense = expense($this, $this->bursar);

    $this->actingAs($this->bursar)->post(BRIGHT_SCHOOL."/finance/expenses/{$expense->public_id}/attachments", ['title' => 'Bill', 'file' => UploadedFile::fake()->create('run.exe', 10, 'application/x-msdownload')])
        ->assertSessionHasErrors('file');
    $this->actingAs($this->bursar)->post(BRIGHT_SCHOOL."/finance/expenses/{$expense->public_id}/attachments", ['title' => 'ECG bill', 'file' => UploadedFile::fake()->create('bill.pdf', 40, 'application/pdf')])
        ->assertSessionHasNoErrors();
    $attachment = inSchool($this->bright, fn () => FinanceAttachment::query()->sole());

    expect($attachment->path)->toContain((string) $this->bright->id)
        ->and($attachment->sha256)->toHaveLength(64);
    $this->actingAs($this->bursar)->get(BRIGHT_SCHOOL."/finance/attachments/{$attachment->public_id}")->assertOk();
    $this->actingAs(schoolManager($this->bright, SchoolRole::Teacher))->get(BRIGHT_SCHOOL."/finance/attachments/{$attachment->public_id}")->assertForbidden();
    $this->actingAs($this->f['royalOwner'])->get(ROYAL_SCHOOL."/finance/attachments/{$attachment->public_id}")->assertNotFound();
});

it('works out collection, outstanding, class and income reports from the records', function () {
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->terms[2]);
    payFees($this->bright, $this->owner, $this->f['ama'], '500.00');
    payFees($this->bright, $this->owner, $this->f['kofi'], '200.00', type: PaymentMethodType::MobileMoney, reference: 'MOMO-1');
    $reversed = payFees($this->bright, $this->owner, $this->f['yaw'], '100.00');
    inSchool($this->bright, fn () => app(FeePaymentService::class)->reverse($this->owner, $reversed, 'Wrong student'));
    approvedExpense($this, $this->owner, ['amount' => '300.00']);
    expense($this, $this->bursar, ['amount' => '999.00']); // pending: not counted
    $reports = fn (string $type, array $filters = []) => inSchool($this->bright, fn () => app(FinanceReports::class)->run($type, $filters));

    $collection = $reports('fee-collection', ['term' => $this->terms[2]->id]);
    expect($collection['totals'])->toMatchArray(['number' => '3 invoices', 'total' => '1500.00', 'paid' => '700.00', 'balance' => '800.00'])
        ->and($collection['summary'][0]['value'])->toBe('46.7%');

    $outstanding = $reports('outstanding');
    expect(collect($outstanding['rows'])->pluck('balance')->sort()->values()->all())->toBe(['300.00', '500.00'])
        ->and($outstanding['totals']['balance'])->toBe('800.00');

    $byClass = collect($reports('class-summary', ['term' => $this->terms[2]->id])['rows'])->keyBy('class');
    expect($byClass['Basic 1'])->toMatchArray(['students' => 2, 'billed' => '1000.00', 'paid' => '700.00', 'balance' => '300.00'])
        ->and($byClass['Basic 2'])->toMatchArray(['students' => 1, 'paid' => '0.00']);

    $history = $reports('payment-history', ['from' => '2027-01-01', 'to' => '2027-01-31']);
    expect($history['totals']['amount'])->toBe('700.00')->and($history['rows'])->toHaveCount(3);

    $income = collect($reports('income-expenditure', ['term' => $this->terms[2]->id])['rows'])->keyBy('line');
    expect($income['School fees and charges']['amount'])->toBe('700.00')
        ->and($income['Total expenditure']['amount'])->toBe('300.00')
        ->and($reports('income-expenditure', ['term' => $this->terms[2]->id])['totals']['amount'])->toBe('400.00');

    $daily = $reports('daily-collection', ['from' => '2027-01-15', 'to' => '2027-01-15']);
    expect($daily['rows'])->toHaveCount(1)->and($daily['rows'][0])->toMatchArray(['count' => 2, 'cash' => '500.00', 'mobile_money' => '200.00', 'net' => '700.00']);
});

it('builds the finance dashboard from real records only, with no SaaS revenue', function () {
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/finance')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/finance/dashboard')->missing('dashboard')
            ->loadDeferredProps(fn (Assert $deferred) => $deferred->where('dashboard.totals.invoiced', '0.00')->where('dashboard.totals.collected', '0.00')->where('dashboard.totals.collectionRate', null)));

    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear'], ['due_days' => 0]);
    billTerm($this->bright, $this->owner, $this->terms[2], ['issue_date' => '2027-01-10']);
    payFees($this->bright, $this->owner, $this->f['ama'], '500.00');
    approvedExpense($this, $this->owner, ['amount' => '120.00']);

    $data = inSchool($this->bright, fn () => app(FinanceDashboard::class)->build($this->owner, ['term' => (string) $this->terms[2]->id]));
    expect($data['totals'])->toMatchArray(['invoiced' => '1500.00', 'invoiceCount' => 3, 'outstanding' => '1000.00', 'overdue' => '1000.00', 'overdueCount' => 2, 'collected' => '500.00', 'expenses' => '120.00', 'net' => '380.00'])
        ->and($data['recentPayments'])->toHaveCount(1)
        ->and(json_encode($data))->not->toContain('mrr')->not->toContain('subscription');

    // A bursar sees the totals but not the approval queue; teachers do not see the dashboard at all.
    $bursar = inSchool($this->bright, fn () => app(FinanceDashboard::class)->build($this->bursar, []));
    expect($bursar['pendingApprovals'] ?? null)->toBeNull();
    $this->actingAs(schoolManager($this->bright, SchoolRole::Teacher))->get(BRIGHT_SCHOOL.'/finance')->assertForbidden();
});

it('renders every finance report page', function () {
    $this->actingAs($this->owner);

    foreach (array_keys(FinanceReports::TYPES) as $type) {
        $this->get(BRIGHT_SCHOOL."/finance/reports/{$type}")->assertOk()->assertInertia(fn (Assert $page) => $page->component('school/reports/show')->where('report.key', $type));
    }

    $this->get(BRIGHT_SCHOOL.'/finance/reports')->assertOk()->assertInertia(fn (Assert $page) => $page->component('school/reports/index')->has('reports', count(FinanceReports::TYPES)));
    $this->get(BRIGHT_SCHOOL.'/finance/reports/mrr')->assertNotFound();
    expect(inSchool($this->bright, fn () => ExpenseCategory::query()->count()))->toBe(2);
});
