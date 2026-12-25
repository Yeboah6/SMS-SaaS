<?php

namespace App\Services\Finance;

use App\Enums\Finance\ExpenseStatus;
use App\Enums\Finance\FeeInvoiceItemKind;
use App\Enums\Finance\FeePaymentSource;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Finance\PaymentMethodType;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\SchoolClass;
use App\Models\Finance\Expense;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeeInvoiceItem;
use App\Models\Finance\FeePayment;
use App\Models\Finance\FeeRefund;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Financial reports, computed from the school's own records each time (nothing is cached or estimated). Money is
 * summed with exact decimals. "Collected" means payments that were not reversed, less refunds; "outstanding" is what
 * is left on invoices that are not cancelled. Each report returns columns, rows and totals for the shared report page.
 */
class FinanceReports
{
    public const TYPES = [
        'fee-collection' => ['Fee collection', 'What was billed and how much of it has been collected, invoice by invoice.'],
        'outstanding' => ['Outstanding fees', 'Students who still owe money, with overdue amounts.'],
        'payment-history' => ['Payment history', 'Every payment received, with method, reference and status.'],
        'daily-collection' => ['Daily collection', 'Money received each day, by payment method.'],
        'termly-collection' => ['Termly collection', 'Billing and collection for each term of an academic year.'],
        'annual-collection' => ['Annual collection', 'Billing and collection for each academic year.'],
        'class-summary' => ['Collection by class', 'Billing and collection for each class (the class the student was in when billed).'],
        'expenses' => ['Expenses', 'Approved expenses by date and category.'],
        'discounts' => ['Discounts and scholarships', 'Reductions applied to invoices.'],
        'income-expenditure' => ['Income and expenditure', 'Money collected against approved expenses for a period.'],
    ];

    public function __construct(private readonly FinanceSettings $settings) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function run(string $type, array $filters): array
    {
        return match ($type) {
            'fee-collection' => $this->feeCollection($filters),
            'outstanding' => $this->outstanding($filters),
            'payment-history' => $this->paymentHistory($filters),
            'daily-collection' => $this->dailyCollection($filters),
            'termly-collection' => $this->termlyCollection($filters),
            'annual-collection' => $this->annualCollection(),
            'class-summary' => $this->classSummary($filters),
            'expenses' => $this->expenses($filters),
            'discounts' => $this->discounts($filters),
            'income-expenditure' => $this->incomeExpenditure($filters),
        };
    }

    /** Net money received in a period: payments not reversed, less refunds completed in the period. */
    public function collected(?string $from, ?string $to): Money
    {
        $currency = $this->settings->currency();
        $received = FeePayment::query()->whereIn('status', FeePaymentStatus::countedValues())
            ->when($from, fn ($q) => $q->where('payment_date', '>=', $from))->when($to, fn ($q) => $q->where('payment_date', '<=', $to))
            ->sum('amount');
        $refunded = $this->completedRefunds($from, $to)->sum('amount');

        return $this->money($received, $currency)->minus($this->money($refunded, $currency));
    }

    /**
     * Refunds completed (paid back by the school, or confirmed as made by the provider) in a period, on payments that
     * were not reversed. Refunds still awaiting the provider are never in here (Phase 11.1).
     *
     * @return Builder<FeeRefund>
     */
    public function completedRefunds(?string $from, ?string $to): Builder
    {
        return FeeRefund::query()->completed()->whereHas('payment', fn ($q) => $q->where('status', '!=', FeePaymentStatus::Reversed->value))
            ->when($from, fn ($q) => $q->where('refunded_on', '>=', $from))->when($to, fn ($q) => $q->where('refunded_on', '<=', $to));
    }

    /** Refunds recorded but still awaiting the payment provider (not deducted anywhere until confirmed). */
    public function refundsAwaitingProvider(): Money
    {
        return $this->money(FeeRefund::query()->awaitingProvider()->sum('amount'), $this->settings->currency());
    }

    public function approvedExpenses(?string $from, ?string $to): Money
    {
        $sum = Expense::query()->where('status', ExpenseStatus::Approved->value)
            ->when($from, fn ($q) => $q->where('expense_date', '>=', $from))->when($to, fn ($q) => $q->where('expense_date', '<=', $to))
            ->sum('amount');

        return $this->money($sum, $this->settings->currency());
    }

    /**
     * Invoices (not cancelled) matching the term, year, class and kind filters.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<FeeInvoice>
     */
    public function invoices(array $filters): Builder
    {
        return FeeInvoice::query()->notCancelled()
            ->when($filters['term'] ?? null, fn ($q, $id) => $q->where('academic_term_id', $id))
            ->when(($filters['year'] ?? null) && ! ($filters['term'] ?? null), fn ($q) => $q->where('academic_year_id', $filters['year']))
            ->when($filters['class'] ?? null, fn ($q, $id) => $q->where('school_class_id', $id))
            ->when($filters['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind));
    }

    /**
     * Date range of the term or year filter, else the from/to filters.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: ?string, 1: ?string}
     */
    public function range(array $filters): array
    {
        if ($filters['term'] ?? null) {
            $term = AcademicTerm::query()->find($filters['term']);

            return [$term?->start_date->toDateString(), $term?->end_date->toDateString()];
        }

        if ($filters['year'] ?? null) {
            $year = AcademicYear::query()->find($filters['year']);

            return [$year?->start_date->toDateString(), $year?->end_date->toDateString()];
        }

        return [$filters['from'] ?? null, $filters['to'] ?? null];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function feeCollection(array $filters): array
    {
        $currency = $this->settings->currency();
        $invoices = $this->invoices($filters)
            ->when($filters['status'] ?? null, fn ($q, $status) => $status === 'overdue' ? $q->overdue() : $q->where('status', $status))
            ->with(['student:id,first_name,middle_name,last_name,admission_number', 'schoolClass:id,name', 'term:id,name'])
            ->orderBy('issue_date')->orderBy('id')->get();
        $billed = $this->sum($invoices, 'total', $currency);
        $paid = $this->sum($invoices, 'amount_paid', $currency);

        return [
            'columns' => [
                $this->col('number', 'Invoice'), $this->col('student', 'Student'), $this->col('class', 'Class'), $this->col('term', 'Term'),
                $this->col('total', 'Billed', 'money'), $this->col('paid', 'Collected', 'money'), $this->col('balance', 'Balance', 'money'), $this->col('status', 'Status', 'status'),
            ],
            'rows' => $invoices->map(fn (FeeInvoice $i) => [
                'number' => $i->number, 'link' => "/school/finance/invoices/{$i->public_id}", 'student' => $this->studentLabel($i->student),
                'class' => $i->schoolClass?->name, 'term' => $i->term?->name, 'total' => (string) $i->total, 'paid' => (string) $i->amount_paid,
                'balance' => $i->balance()->amount(), 'status' => $i->displayStatus(),
            ])->all(),
            'totals' => [
                'number' => $invoices->count().' invoices', 'total' => $billed, 'paid' => $paid,
                'balance' => Money::of($billed, $currency)->minus(Money::of($paid, $currency))->amount(),
            ],
            'summary' => [['label' => 'Collection rate', 'value' => $this->rate($paid, $billed)]],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function outstanding(array $filters): array
    {
        $currency = $this->settings->currency();
        $today = CarbonImmutable::today();
        $invoices = $this->invoices($filters)->open()->whereColumn('amount_paid', '<', 'total')
            ->when(($filters['status'] ?? null) === 'overdue', fn ($q) => $q->overdue())
            ->with(['student:id,public_id,first_name,middle_name,last_name,admission_number', 'schoolClass:id,name'])->get();
        $rows = $invoices->groupBy('student_id')->map(function (Collection $group) use ($currency, $today) {
            $student = $group->first()->student;
            $balance = $group->reduce(fn (Money $t, FeeInvoice $i) => $t->plus($i->balance()), Money::zero($currency));
            $overdue = $group->filter(fn (FeeInvoice $i) => $i->isOverdue($today))->reduce(fn (Money $t, FeeInvoice $i) => $t->plus($i->balance()), Money::zero($currency));

            return [
                'student' => $this->studentLabel($student), 'link' => "/school/finance/accounts/{$student?->public_id}",
                'class' => $group->sortByDesc('issue_date')->first()->schoolClass?->name, 'invoices' => $group->count(),
                'oldest' => $group->min(fn (FeeInvoice $i) => $i->due_date->toDateString()), 'balance' => $balance->amount(), 'overdue' => $overdue->amount(),
            ];
        })->sortBy('student')->values();

        return [
            'columns' => [
                $this->col('student', 'Student'), $this->col('class', 'Class'), $this->col('invoices', 'Open invoices', 'number'),
                $this->col('oldest', 'Oldest due', 'date'), $this->col('balance', 'Balance', 'money'), $this->col('overdue', 'Overdue', 'money'),
            ],
            'rows' => $rows->all(),
            'totals' => [
                'student' => $rows->count().' students', 'invoices' => $rows->sum('invoices'),
                'balance' => $this->sumRows($rows, 'balance', $currency), 'overdue' => $this->sumRows($rows, 'overdue', $currency),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function paymentHistory(array $filters): array
    {
        $currency = $this->settings->currency();
        $payments = FeePayment::query()
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('payment_date', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('payment_date', '<=', $d))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['method'] ?? null, fn ($q, $m) => $q->where('method_type', $m))
            ->with(['student:id,first_name,middle_name,last_name,admission_number', 'method:id,name', 'receiver:id,name'])
            ->withSum(['refunds as awaiting_refund' => fn ($q) => $q->awaitingProvider()], 'amount')
            ->orderBy('payment_date')->orderBy('id')->get();
        $counted = $payments->filter(fn (FeePayment $p) => $p->status !== FeePaymentStatus::Reversed);
        $awaiting = fn (FeePayment $p) => Money::of(is_numeric($p->awaiting_refund) ? (string) $p->awaiting_refund : '0', $currency)->amount();

        return [
            'columns' => [
                $this->col('date', 'Date', 'date'), $this->col('receipt', 'Receipt'), $this->col('student', 'Student'), $this->col('method', 'Method'),
                $this->col('reference', 'Reference'), $this->col('amount', 'Amount', 'money'), $this->col('refunded', 'Refunded', 'money'),
                $this->col('awaiting', 'Refund awaiting provider', 'money'), $this->col('status', 'Status', 'status'), $this->col('receivedBy', 'Received by'),
            ],
            'rows' => $payments->map(fn (FeePayment $p) => [
                'date' => $p->payment_date->toDateString(), 'receipt' => $p->receipt_number, 'link' => "/school/finance/payments/{$p->public_id}",
                'student' => $this->studentLabel($p->student), 'method' => $p->method?->name, 'reference' => $p->transaction_reference,
                'amount' => (string) $p->amount, 'refunded' => (string) $p->refunded_amount, 'awaiting' => $awaiting($p), 'status' => $p->status->value,
                'receivedBy' => $p->receiver?->name ?? ($p->source === FeePaymentSource::Online ? 'Online checkout' : null),
            ])->all(),
            'totals' => [
                'receipt' => $payments->count().' payments', 'amount' => $this->sum($counted, 'amount', $currency), 'refunded' => $this->sum($counted, 'refunded_amount', $currency),
                'awaiting' => $counted->reduce(fn (Money $t, FeePayment $p) => $t->plus(Money::of($awaiting($p), $currency)), Money::zero($currency))->amount(),
            ],
            'summary' => [
                ['label' => 'Totals leave out reversed payments', 'value' => ($payments->count() - $counted->count()).' reversed'],
                ['label' => 'Refunds awaiting the provider (not in "Refunded")', 'value' => (string) Money::of($counted->reduce(fn (Money $t, FeePayment $p) => $t->plus(Money::of($awaiting($p), $currency)), Money::zero($currency))->amount(), $currency)],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function dailyCollection(array $filters): array
    {
        $currency = $this->settings->currency();
        $to = $filters['to'] ?? CarbonImmutable::today()->toDateString();
        $from = $filters['from'] ?? CarbonImmutable::parse($to)->subDays(13)->toDateString();

        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 92) {
            $from = CarbonImmutable::parse($to)->subDays(92)->toDateString();
        }

        $payments = FeePayment::query()->whereIn('status', FeePaymentStatus::countedValues())->whereBetween('payment_date', [$from, $to])->get(['payment_date', 'method_type', 'amount']);
        $refunds = $this->completedRefunds($from, $to)->get(['refunded_on', 'amount']);
        $types = PaymentMethodType::cases();
        $rows = collect();

        for ($day = CarbonImmutable::parse($from); $day->lte(CarbonImmutable::parse($to)); $day = $day->addDay()) {
            $date = $day->toDateString();
            $ofDay = $payments->filter(fn (FeePayment $p) => $p->payment_date->toDateString() === $date);
            $refunded = $this->sum($refunds->filter(fn (FeeRefund $r) => $r->refunded_on->toDateString() === $date), 'amount', $currency);
            $row = ['date' => $date, 'count' => $ofDay->count()];

            foreach ($types as $type) {
                $row[$type->value] = $this->sum($ofDay->filter(fn (FeePayment $p) => $p->method_type === $type), 'amount', $currency);
            }

            $row['refunds'] = $refunded;
            $row['net'] = Money::of($this->sum($ofDay, 'amount', $currency), $currency)->minus(Money::of($refunded, $currency))->amount();
            $rows->push($row);
        }

        $totals = ['date' => 'Total', 'count' => $rows->sum('count'), 'refunds' => $this->sumRows($rows, 'refunds', $currency), 'net' => $this->sumRows($rows, 'net', $currency)];

        foreach ($types as $type) {
            $totals[$type->value] = $this->sumRows($rows, $type->value, $currency);
        }

        return [
            'columns' => [
                $this->col('date', 'Date', 'date'), $this->col('count', 'Payments', 'number'),
                ...array_map(fn (PaymentMethodType $t) => $this->col($t->value, $t->label(), 'money'), $types),
                $this->col('refunds', 'Refunds', 'money'), $this->col('net', 'Net received', 'money'),
            ],
            'rows' => $rows->reverse()->values()->all(),
            'totals' => $totals,
            'summary' => [['label' => 'Refunds awaiting the provider (not deducted)', 'value' => (string) $this->refundsAwaitingProvider()]],
            'period' => ['from' => $from, 'to' => $to],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function termlyCollection(array $filters): array
    {
        $currency = $this->settings->currency();
        $year = ($filters['year'] ?? null) ? AcademicYear::query()->find($filters['year']) : AcademicYear::query()->orderByDesc('start_date')->first();
        $terms = $year ? AcademicTerm::query()->where('academic_year_id', $year->getKey())->orderBy('term_number')->get() : collect();
        $rows = $terms->map(fn (AcademicTerm $t) => $this->periodRow($t->name, $this->invoices(['term' => $t->getKey()]), $t->start_date->toDateString(), $t->end_date->toDateString(), $currency));

        return $this->periodTable($rows, $currency, 'Term') + ['period' => ['year' => $year?->name]];
    }

    /**
     * @return array<string, mixed>
     */
    private function annualCollection(): array
    {
        $currency = $this->settings->currency();
        $rows = AcademicYear::query()->orderByDesc('start_date')->get()
            ->map(fn (AcademicYear $y) => $this->periodRow($y->name, $this->invoices(['year' => $y->getKey()]), $y->start_date->toDateString(), $y->end_date->toDateString(), $currency));

        return $this->periodTable($rows, $currency, 'Academic year');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function classSummary(array $filters): array
    {
        $currency = $this->settings->currency();
        $invoices = $this->invoices($filters)->get(['id', 'school_class_id', 'student_id', 'subtotal', 'reductions_total', 'total', 'amount_paid', 'currency']);
        $classes = SchoolClass::query()->whereIn('id', $invoices->pluck('school_class_id')->filter()->unique()->all() ?: [0])->get()->keyBy('id');
        $rows = $invoices->groupBy(fn (FeeInvoice $i) => $i->school_class_id ?? 0)->map(function (Collection $group, $classId) use ($classes, $currency) {
            $billed = $this->sum($group, 'total', $currency);
            $paid = $this->sum($group, 'amount_paid', $currency);
            $class = $classes[$classId] ?? null;

            return [
                'class' => $class?->name ?? 'No class', 'level' => $class?->level ?? 999, 'students' => $group->pluck('student_id')->unique()->count(),
                'gross' => $this->sum($group, 'subtotal', $currency), 'reductions' => $this->sum($group, 'reductions_total', $currency), 'billed' => $billed, 'paid' => $paid,
                'balance' => Money::of($billed, $currency)->minus(Money::of($paid, $currency))->amount(), 'rate' => $this->rate($paid, $billed),
            ];
        })->sortBy([['level', 'asc'], ['class', 'asc']])->values();

        return [
            'columns' => [
                $this->col('class', 'Class'), $this->col('students', 'Students billed', 'number'), $this->col('gross', 'Fees', 'money'),
                $this->col('reductions', 'Discounts and scholarships', 'money'), $this->col('billed', 'Billed', 'money'), $this->col('paid', 'Collected', 'money'),
                $this->col('balance', 'Outstanding', 'money'), $this->col('rate', 'Collected %'),
            ],
            'rows' => $rows->all(),
            'totals' => [
                'class' => 'All classes', 'students' => $rows->sum('students'), 'gross' => $this->sumRows($rows, 'gross', $currency),
                'reductions' => $this->sumRows($rows, 'reductions', $currency), 'billed' => $this->sumRows($rows, 'billed', $currency), 'paid' => $this->sumRows($rows, 'paid', $currency),
                'balance' => $this->sumRows($rows, 'balance', $currency), 'rate' => $this->rate($this->sumRows($rows, 'paid', $currency), $this->sumRows($rows, 'billed', $currency)),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function expenses(array $filters): array
    {
        $currency = $this->settings->currency();
        $expenses = Expense::query()->where('status', ExpenseStatus::Approved->value)
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('expense_date', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('expense_date', '<=', $d))
            ->when($filters['term'] ?? null, fn ($q, $id) => $q->where('academic_term_id', $id))
            ->when(($filters['year'] ?? null) && ! ($filters['term'] ?? null), fn ($q) => $q->where('academic_year_id', $filters['year']))
            ->when($filters['category'] ?? null, fn ($q, $id) => $q->where('expense_category_id', $id))
            ->with(['category:id,name', 'method:id,name'])->orderBy('expense_date')->orderBy('id')->get();

        return [
            'columns' => [
                $this->col('date', 'Date', 'date'), $this->col('reference', 'Reference'), $this->col('category', 'Category'), $this->col('description', 'Description'),
                $this->col('payee', 'Payee'), $this->col('method', 'Method'), $this->col('amount', 'Amount', 'money'),
            ],
            'rows' => $expenses->map(fn (Expense $e) => [
                'date' => $e->expense_date->toDateString(), 'reference' => $e->reference, 'link' => "/school/finance/expenses/{$e->public_id}", 'category' => $e->category?->name,
                'description' => $e->description, 'payee' => $e->payee, 'method' => $e->method?->name, 'amount' => (string) $e->amount,
            ])->all(),
            'totals' => ['reference' => $expenses->count().' expenses', 'amount' => $this->sum($expenses, 'amount', $currency)],
            'summary' => $expenses->groupBy(fn (Expense $e) => $e->category?->name ?? 'Uncategorised')->sortKeys()
                ->map(fn (Collection $g, string $name) => ['label' => $name, 'value' => (string) Money::of($this->sum($g, 'amount', $currency), $currency)])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function discounts(array $filters): array
    {
        $currency = $this->settings->currency();
        $invoiceIds = $this->invoices($filters)->pluck('id')->all();
        $lines = FeeInvoiceItem::query()->whereIn('fee_invoice_id', $invoiceIds ?: [0])
            ->whereIn('kind', [FeeInvoiceItemKind::Discount->value, FeeInvoiceItemKind::Scholarship->value])
            ->with(['invoice:id,public_id,number,issue_date,student_id', 'invoice.student:id,first_name,middle_name,last_name,admission_number'])->orderBy('id')->get();
        $scholarships = $lines->filter(fn (FeeInvoiceItem $l) => $l->kind === FeeInvoiceItemKind::Scholarship);
        $discounts = $lines->filter(fn (FeeInvoiceItem $l) => $l->kind === FeeInvoiceItemKind::Discount);

        return [
            'columns' => [
                $this->col('date', 'Invoice date', 'date'), $this->col('invoice', 'Invoice'), $this->col('student', 'Student'), $this->col('kind', 'Type'),
                $this->col('description', 'Reduction'), $this->col('amount', 'Amount', 'money'),
            ],
            'rows' => $lines->map(fn (FeeInvoiceItem $l) => [
                'date' => $l->invoice?->issue_date?->toDateString(), 'invoice' => $l->invoice?->number, 'link' => "/school/finance/invoices/{$l->invoice?->public_id}",
                'student' => $this->studentLabel($l->invoice?->student), 'kind' => $l->kind === FeeInvoiceItemKind::Scholarship ? 'Scholarship' : 'Discount',
                'description' => $l->description, 'amount' => $this->abs($l->amount, $currency)->amount(),
            ])->values()->all(),
            'totals' => ['invoice' => $lines->count().' reductions', 'amount' => $this->sumAbs($lines, $currency)],
            'summary' => [
                ['label' => 'Scholarships', 'value' => (string) Money::of($this->sumAbs($scholarships, $currency), $currency)],
                ['label' => 'Discounts', 'value' => (string) Money::of($this->sumAbs($discounts, $currency), $currency)],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function incomeExpenditure(array $filters): array
    {
        $currency = $this->settings->currency();
        [$from, $to] = $this->range($filters);
        $payments = FeePayment::query()->whereIn('status', FeePaymentStatus::countedValues())
            ->when($from, fn ($q) => $q->where('payment_date', '>=', $from))->when($to, fn ($q) => $q->where('payment_date', '<=', $to))->get(['source', 'amount']);
        $refunds = $this->money($this->completedRefunds($from, $to)->sum('amount'), $currency);
        $fees = Money::of($this->sum($payments->filter(fn (FeePayment $p) => $p->source !== FeePaymentSource::Sale), 'amount', $currency), $currency);
        $sales = Money::of($this->sum($payments->filter(fn (FeePayment $p) => $p->source === FeePaymentSource::Sale), 'amount', $currency), $currency);
        $income = $fees->plus($sales)->minus($refunds);
        $expenses = Expense::query()->where('status', ExpenseStatus::Approved->value)
            ->when($from, fn ($q) => $q->where('expense_date', '>=', $from))->when($to, fn ($q) => $q->where('expense_date', '<=', $to))
            ->with('category:id,name')->get();
        $spent = Money::of($this->sum($expenses, 'amount', $currency), $currency);

        return [
            'columns' => [$this->col('section', 'Section'), $this->col('line', 'Item'), $this->col('amount', 'Amount', 'money')],
            'rows' => [
                ['section' => 'Income', 'line' => 'School fees and charges', 'amount' => $fees->amount()],
                ['section' => 'Income', 'line' => 'Inventory sales', 'amount' => $sales->amount()],
                ['section' => 'Income', 'line' => 'Less refunds', 'amount' => $refunds->isZero() ? '0.00' : '-'.$refunds->amount()],
                ['section' => 'Income', 'line' => 'Total income', 'amount' => $income->amount(), 'strong' => true],
                ...$expenses->groupBy(fn (Expense $e) => $e->category?->name ?? 'Uncategorised')->sortKeys()
                    ->map(fn (Collection $g, string $name) => ['section' => 'Expenditure', 'line' => $name, 'amount' => $this->sum($g, 'amount', $currency)])->values()->all(),
                ['section' => 'Expenditure', 'line' => 'Total expenditure', 'amount' => $spent->amount(), 'strong' => true],
            ],
            'totals' => ['section' => 'Surplus (deficit)', 'amount' => $income->minus($spent)->amount()],
            'summary' => [
                ['label' => 'Refunds awaiting the provider (not deducted)', 'value' => (string) $this->refundsAwaitingProvider()],
                ['label' => 'Stock purchases', 'value' => 'counted once, through their approved expenses'],
            ],
            'period' => ['from' => $from, 'to' => $to],
        ];
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param  Builder<FeeInvoice>  $invoices
     * @return array<string, mixed>
     */
    private function periodRow(string $label, Builder $invoices, string $from, string $to, string $currency): array
    {
        $rows = $invoices->get(['total', 'amount_paid', 'reductions_total', 'currency']);
        $billed = $this->sum($rows, 'total', $currency);
        $paid = $this->sum($rows, 'amount_paid', $currency);

        return [
            'period' => $label, 'invoices' => $rows->count(), 'reductions' => $this->sum($rows, 'reductions_total', $currency), 'billed' => $billed, 'paid' => $paid,
            'balance' => Money::of($billed, $currency)->minus(Money::of($paid, $currency))->amount(), 'rate' => $this->rate($paid, $billed),
            'received' => $this->collected($from, $to)->amount(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function periodTable(Collection $rows, string $currency, string $label): array
    {
        return [
            'columns' => [
                $this->col('period', $label), $this->col('invoices', 'Invoices', 'number'), $this->col('reductions', 'Discounts and scholarships', 'money'),
                $this->col('billed', 'Billed', 'money'), $this->col('paid', 'Collected on these invoices', 'money'), $this->col('balance', 'Outstanding', 'money'),
                $this->col('rate', 'Collected %'), $this->col('received', 'Money received in the period', 'money'),
            ],
            'rows' => $rows->values()->all(),
            'totals' => [
                'period' => 'Total', 'invoices' => $rows->sum('invoices'), 'reductions' => $this->sumRows($rows, 'reductions', $currency),
                'billed' => $this->sumRows($rows, 'billed', $currency), 'paid' => $this->sumRows($rows, 'paid', $currency), 'balance' => $this->sumRows($rows, 'balance', $currency),
                'rate' => $this->rate($this->sumRows($rows, 'paid', $currency), $this->sumRows($rows, 'billed', $currency)),
            ],
        ];
    }

    /**
     * @return array{key: string, label: string, type: string}
     */
    private function col(string $key, string $label, string $type = 'text'): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type];
    }

    private function money(mixed $sum, string $currency): Money
    {
        return Money::of(is_numeric($sum) ? (string) $sum : '0', $currency)->round();
    }

    private function abs(mixed $amount, string $currency): Money
    {
        return Money::of(ltrim((string) $amount, '-'), $currency);
    }

    private function sum(Collection $rows, string $column, string $currency): string
    {
        return $rows->reduce(fn (Money $t, $row) => $t->plus(Money::of((string) ($row->{$column} ?? '0'), $currency)), Money::zero($currency))->amount();
    }

    private function sumAbs(Collection $rows, string $currency): string
    {
        return $rows->reduce(fn (Money $t, $row) => $t->plus($this->abs($row->amount, $currency)), Money::zero($currency))->amount();
    }

    private function sumRows(Collection $rows, string $key, string $currency): string
    {
        return $rows->reduce(fn (Money $t, array $row) => $t->plus(Money::of((string) ($row[$key] ?? '0'), $currency)), Money::zero($currency))->amount();
    }

    private function rate(string $part, string $whole): string
    {
        $whole = BigDecimal::of($whole);

        if (! $whole->isPositive()) {
            return '—';
        }

        return (string) BigDecimal::of($part)->multipliedBy(100)->dividedBy($whole, 1, RoundingMode::HalfUp).'%';
    }

    private function studentLabel(mixed $student): ?string
    {
        return $student ? trim($student->full_name.' ('.$student->admission_number.')') : null;
    }
}
