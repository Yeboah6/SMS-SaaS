<?php

namespace App\Services\Finance;

use App\Enums\Finance\ExpenseStatus;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Finance\PaymentMethodType;
use App\Enums\Inventory\SaleStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Models\Finance\Expense;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\Finance\FeeRefund;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventorySale;
use App\Models\User;
use App\Support\Money;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * The school's finance dashboard, computed from its own invoices, payments, refunds, expenses and sales. Billing
 * totals follow the year/term filter (or the issue dates when only a date range is given); money received and spent
 * follow the period. Lists the user has no permission for are left out rather than shown empty. There is no SaaS
 * revenue here: that is the platform's business, not the school's.
 */
class FinanceDashboard
{
    public function __construct(private readonly FinanceSettings $settings, private readonly FinanceReports $reports) {}

    /**
     * @param  array<string, mixed>  $filters  year, term, from, to
     * @return array<string, mixed>
     */
    public function build(User $user, array $filters): array
    {
        $currency = $this->settings->currency();
        [$from, $to] = $this->reports->range($filters);
        $today = CarbonImmutable::today();
        $invoices = $this->reports->invoices($filters)
            ->when(! ($filters['term'] ?? null) && ! ($filters['year'] ?? null), fn ($q) => $q
                ->when($from, fn ($q) => $q->where('issue_date', '>=', $from))->when($to, fn ($q) => $q->where('issue_date', '<=', $to)))
            ->get(['id', 'status', 'total', 'amount_paid', 'due_date', 'currency']);
        $invoiced = $invoices->reduce(fn (Money $t, FeeInvoice $i) => $t->plus(Money::of((string) $i->total, $currency)), Money::zero($currency));
        $paidOnInvoices = $invoices->reduce(fn (Money $t, FeeInvoice $i) => $t->plus(Money::of((string) $i->amount_paid, $currency)), Money::zero($currency));
        $open = $invoices->filter(fn (FeeInvoice $i) => $i->status->isOpen());
        $outstanding = $open->reduce(fn (Money $t, FeeInvoice $i) => $t->plus($i->balance()), Money::zero($currency));
        $overdueInvoices = $open->filter(fn (FeeInvoice $i) => $i->isOverdue($today));
        $overdue = $overdueInvoices->reduce(fn (Money $t, FeeInvoice $i) => $t->plus($i->balance()), Money::zero($currency));
        $collected = $this->reports->collected($from, $to);
        $spent = $this->reports->approvedExpenses($from, $to);
        $can = fn (Permission $p) => $user->hasPermissionTo($p->value);

        return [
            'currency' => $currency,
            'period' => ['from' => $from, 'to' => $to],
            'totals' => [
                'invoiced' => $invoiced->amount(),
                'invoiceCount' => $invoices->count(),
                'paidOnInvoices' => $paidOnInvoices->amount(),
                'collectionRate' => $invoiced->isPositive() ? (string) $paidOnInvoices->decimal()->multipliedBy(100)->dividedBy($invoiced->decimal(), 1, RoundingMode::HalfUp) : null,
                'outstanding' => $outstanding->amount(),
                'openCount' => $open->filter(fn (FeeInvoice $i) => $i->balance()->isPositive())->count(),
                'overdue' => $overdue->amount(),
                'overdueCount' => $overdueInvoices->count(),
                'collected' => $collected->amount(),
                'expenses' => $spent->amount(),
                'net' => $collected->minus($spent)->amount(),
            ],
            'trend' => $this->trend($from, $to, $currency),
            'byMethod' => $this->byMethod($from, $to, $currency),
            'recentPayments' => $can(Permission::FinancePaymentsView) ? $this->recentPayments() : null,
            'recentExpenses' => $can(Permission::FinanceExpensesView) ? $this->recentExpenses() : null,
            'lowStock' => $can(Permission::InventoryView) ? $this->lowStock() : null,
            'recentSales' => $can(Permission::InventorySalesView) ? $this->recentSales() : null,
            'pendingApprovals' => $can(Permission::FinanceExpensesApprove)
                ? Expense::query()->where('status', ExpenseStatus::Pending->value)->count() : null,
            // Phase 11.1: refunds recorded but not yet confirmed as made by the payment provider (not deducted anywhere).
            'refundsAwaitingProvider' => $can(Permission::FinancePaymentsView)
                ? ['count' => FeeRefund::query()->awaitingProvider()->count(), 'amount' => $this->reports->refundsAwaitingProvider()->amount()] : null,
        ];
    }

    /**
     * Money received and spent per month: the months of the period (at most 24), else the last 12 months.
     *
     * @return array<int, array{month: string, label: string, collected: float, expenses: float}>
     */
    private function trend(?string $from, ?string $to, string $currency): array
    {
        $end = CarbonImmutable::parse($to ?? 'today')->startOfMonth();
        $start = $from ? CarbonImmutable::parse($from)->startOfMonth() : $end->subMonths(11);

        if ($start->diffInMonths($end) > 23) {
            $start = $end->subMonths(23);
        }

        $rangeFrom = $start->toDateString();
        $rangeTo = $end->endOfMonth()->toDateString();
        $payments = FeePayment::query()->whereIn('status', FeePaymentStatus::countedValues())->whereBetween('payment_date', [$rangeFrom, $rangeTo])->get(['payment_date', 'amount']);
        $refunds = $this->reports->completedRefunds($rangeFrom, $rangeTo)->get(['refunded_on', 'amount']);
        $expenses = Expense::query()->where('status', ExpenseStatus::Approved->value)->whereBetween('expense_date', [$rangeFrom, $rangeTo])->get(['expense_date', 'amount']);
        $months = [];

        for ($month = $start; $month->lte($end); $month = $month->addMonth()) {
            $key = $month->format('Y-m');
            $in = $payments->filter(fn ($p) => $p->payment_date->format('Y-m') === $key)
                ->reduce(fn (Money $t, $p) => $t->plus(Money::of((string) $p->amount, $currency)), Money::zero($currency));
            $out = $refunds->filter(fn ($r) => $r->refunded_on->format('Y-m') === $key)
                ->reduce(fn (Money $t, $r) => $t->plus(Money::of((string) $r->amount, $currency)), Money::zero($currency));
            $spent = $expenses->filter(fn ($e) => $e->expense_date->format('Y-m') === $key)
                ->reduce(fn (Money $t, $e) => $t->plus(Money::of((string) $e->amount, $currency)), Money::zero($currency));
            // Chart values only; the figures shown as text come from the exact sums above.
            $months[] = ['month' => $key, 'label' => $month->format('M Y'), 'collected' => (float) $in->minus($out)->amount(), 'expenses' => (float) $spent->amount()];
        }

        return $months;
    }

    /**
     * @return array<int, array{name: string, value: float, amount: string}>
     */
    private function byMethod(?string $from, ?string $to, string $currency): array
    {
        $sums = FeePayment::query()->whereIn('status', FeePaymentStatus::countedValues())
            ->when($from, fn ($q) => $q->where('payment_date', '>=', $from))->when($to, fn ($q) => $q->where('payment_date', '<=', $to))
            ->selectRaw('method_type, SUM(amount) as total')->groupBy('method_type')->pluck('total', 'method_type');

        return collect(PaymentMethodType::cases())->filter(fn (PaymentMethodType $t) => isset($sums[$t->value]))
            ->map(fn (PaymentMethodType $t) => ['name' => $t->label(), 'value' => (float) $sums[$t->value], 'amount' => Money::of((string) $sums[$t->value], $currency)->amount()])
            ->values()->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentPayments(): array
    {
        return FeePayment::query()->with(['student:id,first_name,middle_name,last_name,admission_number', 'method:id,name'])->latest('id')->limit(8)->get()
            ->map(fn (FeePayment $p) => [
                'id' => $p->public_id, 'receipt' => $p->receipt_number, 'student' => $p->student?->full_name, 'amount' => (string) $p->amount,
                'date' => $p->payment_date->toDateString(), 'method' => $p->method?->name, 'status' => $p->status->value,
            ])->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentExpenses(): array
    {
        return Expense::query()->with('category:id,name')->latest('id')->limit(6)->get()
            ->map(fn (Expense $e) => [
                'id' => $e->public_id, 'reference' => $e->reference, 'description' => $e->description, 'category' => $e->category?->name,
                'amount' => (string) $e->amount, 'date' => $e->expense_date->toDateString(), 'status' => $e->status->value,
            ])->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function lowStock(): array
    {
        return InventoryItem::query()->where('status', RecordStatus::Active->value)
            ->whereRaw('quantity_on_hand <= GREATEST(reorder_level, minimum_stock)')->whereRaw('GREATEST(reorder_level, minimum_stock) > 0')
            ->orderBy('quantity_on_hand')->orderBy('name')->limit(8)->get(['public_id', 'name', 'sku', 'unit', 'quantity_on_hand', 'reorder_level', 'minimum_stock'])
            ->map(fn (InventoryItem $i) => [
                'id' => $i->public_id, 'name' => $i->name, 'sku' => $i->sku, 'quantity' => (int) $i->quantity_on_hand,
                'reorderLevel' => max((int) $i->reorder_level, (int) $i->minimum_stock), 'unit' => $i->unit,
            ])->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentSales(): array
    {
        return InventorySale::query()->where('status', SaleStatus::Completed->value)->with('student:id,first_name,middle_name,last_name')
            ->withSum('items as units', 'quantity')->latest('id')->limit(6)->get()
            ->map(fn (InventorySale $s) => [
                'id' => $s->public_id, 'reference' => $s->reference, 'student' => $s->student?->full_name, 'units' => (int) $s->units,
                'total' => (string) $s->total, 'date' => $s->sale_date->toDateString(),
            ])->all();
    }
}
