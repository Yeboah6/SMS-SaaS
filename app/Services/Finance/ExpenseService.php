<?php

namespace App\Services\Finance;

use App\Enums\Finance\ExpenseStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Finance\Expense;
use App\Models\Finance\ExpenseCategory;
use App\Models\Finance\Supplier;
use App\Models\Inventory\InventoryPurchase;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Money the school spends. Every expense is recorded as awaiting approval and is approved (or rejected) by a holder of
 * finance.expenses.approve who did not record it or change it — whatever their role (Phase 11.1, see
 * IndependentApproval); with no other approver it stays pending. Only approved expenses count in reports. An approved
 * expense is never edited or deleted — it is voided with a reason — and its supporting documents stay attached. The
 * expense recorded for a received stock purchase keeps the purchase's amount.
 */
class ExpenseService
{
    use AuthorizesActions;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly FinanceSettings $settings,
        private readonly PaymentMethodService $methods,
        private readonly AuditLogger $audit,
        private readonly IndependentApproval $independence,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function categoryRules(?ExpenseCategory $category = null): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('expense_categories', 'name')->where('school_id', $this->context->id())->ignore($category?->getKey())],
            'description' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(RecordStatus::values())],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveCategory(User $actor, array $data, ?ExpenseCategory $category = null): ExpenseCategory
    {
        $this->authorize($actor, Permission::FinanceExpensesManage);
        $category ??= new ExpenseCategory;
        $created = ! $category->exists;
        $category->forceFill(['name' => $data['name'], 'description' => $data['description'] ?? null, 'status' => $data['status']]);
        $changed = array_keys($category->getDirty());
        $category->save();
        $this->audit->record($created ? 'finance.expense_category.created' : 'finance.expense_category.updated', $category, $created ? ['name' => $category->name] : ['fields' => $changed], null, $actor);

        return $category;
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'expense_category_id' => ['required', 'integer'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'string', FeeSetupService::AMOUNT],
            'expense_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'academic_term_id' => ['nullable', 'integer'],
            'school_payment_method_id' => ['nullable', 'integer'],
            'transaction_reference' => ['nullable', 'string', 'max:100'],
            'supplier_id' => ['nullable', 'string'],
            'payee' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): Expense
    {
        $this->authorize($actor, Permission::FinanceExpensesManage);

        return DB::transaction(function () use ($actor, $data): Expense {
            $expense = (new Expense)->forceFill($this->values($data) + [
                'reference' => $this->settings->nextNumber('expense'),
                'currency' => $this->settings->currency(),
                'recorded_by' => $actor->getKey(),
                'status' => ExpenseStatus::Pending,
            ]);
            $expense->save();
            $this->audit->record('finance.expense.recorded', $expense, ['reference' => $expense->reference, 'amount' => $expense->amount, 'status' => $expense->status->value, 'recorded_by' => $actor->getKey()], null, $actor);

            return $expense;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, Expense $expense, array $data): Expense
    {
        $this->authorize($actor, Permission::FinanceExpensesManage);
        $values = $this->values($data);

        // Checked and changed under the row lock that decisions take: an edit that arrives while (or just after) the
        // expense is approved is refused, so an approved expense never carries an amount its approver did not see.
        DB::transaction(function () use ($actor, $expense, $values): void {
            $locked = Expense::query()->whereKey($expense->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== ExpenseStatus::Pending) {
                throw ValidationException::withMessages(['amount' => 'Only an expense awaiting approval can be changed. Void it and record a new one instead.']);
            }

            $purchase = InventoryPurchase::query()->where('expense_id', $locked->getKey())->first(['id', 'reference', 'total_cost']);

            // The expense of a received purchase records exactly what the purchase cost.
            if ($purchase !== null && ! Money::of($values['amount'], $locked->currency)->equals(Money::of((string) $purchase->total_cost, $locked->currency))) {
                throw ValidationException::withMessages(['amount' => "This expense records stock purchase {$purchase->reference}, so its amount stays at the purchase total ({$purchase->total_cost})."]);
            }

            $locked->forceFill($values);
            $changed = array_keys($locked->getDirty());
            $locked->save();
            $this->audit->record('finance.expense.updated', $locked, ['reference' => $locked->reference, 'fields' => $changed], null, $actor);
        });

        return $expense->refresh();
    }

    public function approve(User $actor, Expense $expense, ?string $note = null): Expense
    {
        return $this->decide($actor, $expense, ExpenseStatus::Approved, $note);
    }

    public function reject(User $actor, Expense $expense, string $note): Expense
    {
        return $this->decide($actor, $expense, ExpenseStatus::Rejected, $note);
    }

    public function void(User $actor, Expense $expense, string $reason): Expense
    {
        $this->authorize($actor, Permission::FinanceExpensesApprove);

        // Under the row lock, so the same expense is never voided (and audited) twice.
        DB::transaction(function () use ($actor, $expense, $reason): void {
            $locked = Expense::query()->whereKey($expense->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== ExpenseStatus::Approved) {
                throw ValidationException::withMessages(['reason' => 'Only an approved expense can be voided.']);
            }

            $locked->forceFill(['status' => ExpenseStatus::Void, 'voided_at' => now(), 'voided_by' => $actor->getKey(), 'void_reason' => $reason])->save();
            $this->audit->record('finance.expense.voided', $locked, ['reference' => $locked->reference, 'reason' => $reason], null, $actor);
        });

        return $expense->refresh();
    }

    /**
     * Why $actor may not decide on the expense (IndependentApproval::REQUESTED or ::CHANGED), or null when they may as
     * far as independence goes (the permission is checked separately).
     */
    public function conflict(User $actor, Expense $expense): ?string
    {
        return $this->independence->conflict($actor, $expense, $expense->recorded_by !== null ? (int) $expense->recorded_by : null, 'finance.expense.updated');
    }

    /**
     * Approves or rejects a pending expense. The row is locked, so two approvers deciding at the same moment cannot both
     * succeed, and the decision is refused to whoever recorded the expense or changed it.
     */
    private function decide(User $actor, Expense $expense, ExpenseStatus $status, ?string $note): Expense
    {
        $this->authorize($actor, Permission::FinanceExpensesApprove);

        DB::transaction(function () use ($actor, $expense, $status, $note): void {
            $locked = Expense::query()->whereKey($expense->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== ExpenseStatus::Pending) {
                throw ValidationException::withMessages(['note' => 'This expense has already been decided.']);
            }

            $conflict = $this->conflict($actor, $locked);

            if ($conflict !== null) {
                throw ValidationException::withMessages(['note' => $conflict === IndependentApproval::REQUESTED
                    ? 'Someone else must approve an expense you recorded.'
                    : 'You changed this expense, so someone else must decide on it.']);
            }

            $decidedAt = now();
            $locked->forceFill(['status' => $status, 'decided_by' => $actor->getKey(), 'decided_at' => $decidedAt, 'decision_note' => $note])->save();
            $this->audit->record('finance.expense.'.($status === ExpenseStatus::Approved ? 'approved' : 'rejected'), $locked, [
                'reference' => $locked->reference,
                'amount' => (string) $locked->amount,
                'decision' => $status->value,
                'recorded_by' => $locked->recorded_by !== null ? (int) $locked->recorded_by : null,
                'decided_by' => $actor->getKey(),
                'decided_at' => $decidedAt->toIso8601String(),
                'note' => $note,
            ], null, $actor);
        });

        return $expense->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function values(array $data): array
    {
        $category = ExpenseCategory::query()->whereKey($data['expense_category_id'])->first();

        if ($category === null) {
            throw ValidationException::withMessages(['expense_category_id' => 'Choose an expense category.']);
        }

        $amount = Money::of($data['amount'], $this->settings->currency())->round();

        if (! $amount->isPositive()) {
            throw ValidationException::withMessages(['amount' => 'The amount must be more than zero.']);
        }

        $method = isset($data['school_payment_method_id']) && $data['school_payment_method_id'] !== '' ? $this->methods->usable($data['school_payment_method_id']) : null;
        $supplier = isset($data['supplier_id']) && $data['supplier_id'] !== '' ? Supplier::query()->where('public_id', $data['supplier_id'])->first() : null;

        if (isset($data['supplier_id']) && $data['supplier_id'] !== '' && $supplier === null) {
            throw ValidationException::withMessages(['supplier_id' => 'Choose a supplier of this school.']);
        }

        $term = isset($data['academic_term_id']) && $data['academic_term_id'] !== ''
            ? AcademicTerm::query()->whereKey($data['academic_term_id'])->first()
            : AcademicTerm::query()->where('start_date', '<=', $data['expense_date'])->where('end_date', '>=', $data['expense_date'])->first();

        return [
            'expense_category_id' => $category->getKey(),
            'description' => $data['description'],
            'amount' => $amount->amount(),
            'expense_date' => $data['expense_date'],
            'academic_term_id' => $term?->getKey(),
            // Between terms the expense still belongs to the academic year that contains its date.
            'academic_year_id' => $term?->academic_year_id
                ?? AcademicYear::query()->where('start_date', '<=', $data['expense_date'])->where('end_date', '>=', $data['expense_date'])->value('id'),
            'school_payment_method_id' => $method?->getKey(),
            'transaction_reference' => $data['transaction_reference'] ?? null,
            'supplier_id' => $supplier?->getKey(),
            'payee' => $data['payee'] ?? $supplier?->name,
            'notes' => $data['notes'] ?? null,
        ];
    }
}
