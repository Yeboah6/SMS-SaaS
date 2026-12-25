<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Finance\FeeInvoiceStatus;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Finance\PaymentMethodType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Services\Finance\FinanceReports;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Finance reports (finance.reports.view), computed from the school's own records on every request. */
class FinanceReportController extends Controller
{
    use PresentsFinance;

    public function index(): Response
    {
        return Inertia::render('school/reports/index', [
            'reports' => collect(FinanceReports::TYPES)->map(fn (array $r, string $key) => ['key' => $key, 'title' => $r[0], 'description' => $r[1]])->values()->all(),
            'base' => '/school/finance/reports',
            'section' => 'Finance',
        ]);
    }

    public function show(Request $request, string $report, FinanceReports $reports): Response
    {
        abort_unless(array_key_exists($report, FinanceReports::TYPES), 404);
        [$filters, $values] = $this->filters($request, [
            'year' => ['nullable', 'integer'],
            'term' => ['nullable', 'integer'],
            'class' => ['nullable', 'integer'],
            'category' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'max:30'],
            'method' => ['nullable', Rule::in(PaymentMethodType::values())],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        return Inertia::render('school/reports/show', [
            'report' => ['key' => $report, 'title' => FinanceReports::TYPES[$report][0], 'description' => FinanceReports::TYPES[$report][1]],
            'result' => $reports->run($report, $filters),
            'filters' => $values,
            'controls' => $this->controls($report),
            'options' => [
                'years' => $this->yearOptions(),
                'classes' => $this->classOptions(),
                'categories' => $this->expenseCategoryOptions(false),
                'methods' => PaymentMethodType::options(),
                'statuses' => match ($report) {
                    'fee-collection' => [...FeeInvoiceStatus::options(), ['value' => 'overdue', 'label' => 'Overdue']],
                    'outstanding' => [['value' => 'overdue', 'label' => 'Overdue only']],
                    'payment-history' => FeePaymentStatus::options(),
                    default => [],
                },
            ],
            'base' => '/school/finance/reports',
            'section' => 'Finance',
            'currency' => $this->currency(),
        ]);
    }

    /**
     * Filters each report understands.
     *
     * @return array<int, string>
     */
    private function controls(string $report): array
    {
        return match ($report) {
            'fee-collection', 'class-summary', 'discounts' => ['year', 'term', 'class', ...($report === 'fee-collection' ? ['status'] : [])],
            'outstanding' => ['year', 'term', 'class', 'status'],
            'payment-history' => ['from', 'to', 'status', 'method'],
            'daily-collection' => ['from', 'to'],
            'termly-collection' => ['yearOnly'],
            'annual-collection' => [],
            'expenses' => ['year', 'term', 'from', 'to', 'category'],
            'income-expenditure' => ['year', 'term', 'from', 'to'],
        };
    }
}
