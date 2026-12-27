<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\Finance\FeeInvoiceStatus;
use App\Enums\Finance\FeePaymentStatus;
use App\Enums\Finance\FeeRefundStatus;
use App\Enums\Finance\PaymentMethodType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\ExportsReports;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\SchoolClass;
use App\Models\Finance\ExpenseCategory;
use App\Services\Finance\FinanceReports;
use App\Services\Reports\ReportExporter;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Finance reports (finance.reports.view), computed from the school's own records on every request. */
class FinanceReportController extends Controller
{
    use ExportsReports, PresentsFinance;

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
        [$filters, $values] = $this->filters($request, $this->rules());

        return Inertia::render('school/reports/show', [
            'report' => ['key' => $report, 'title' => FinanceReports::TYPES[$report][0], 'description' => FinanceReports::TYPES[$report][1]],
            'result' => $this->withPeriod($report, $reports->run($report, $filters), $filters),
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
                    'refunds' => FeeRefundStatus::options(),
                    default => [],
                },
            ],
            'base' => '/school/finance/reports',
            'section' => 'Finance',
            'currency' => $this->currency(),
            'exportFormats' => $request->user()->hasPermissionTo(Permission::ReportsExport->value) ? ReportExporter::FORMATS : [],
            'exportBase' => '/school/finance/reports',
        ]);
    }

    /** Phase 14: the report as CSV, XLSX or PDF (finance.reports.view and reports.export), audited. */
    public function export(Request $request, string $report, FinanceReports $reports): HttpResponse
    {
        abort_unless(array_key_exists($report, FinanceReports::TYPES), 404);
        $format = $request->validate(['format' => ['required', Rule::in(ReportExporter::FORMATS)]])['format'];
        [$filters] = $this->filters($request, $this->rules());
        $result = $this->withPeriod($report, $reports->run($report, $filters), $filters) + ['scope' => ['Whole school', 'School finances (not the platform subscription)']];

        return $this->exportReport($request->user(), 'finance:'.$report, $format, FinanceReports::TYPES[$report][0], FinanceReports::TYPES[$report][1],
            $result, $filters, $this->labels($filters), $this->currency());
    }

    /**
     * Phase 14.1: a report narrowed to a term or year that has no date range of its own names that term or year as its
     * period, on screen and in exports, instead of "not limited to a period". Invoice reports follow the term an
     * invoice was billed for (not dates), so their label says so.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function withPeriod(string $report, array $result, array $filters): array
    {
        if (isset($result['period'])) {
            return $result;
        }

        $billed = in_array($report, ['fee-collection', 'outstanding', 'class-summary', 'discounts', 'fee-categories'], true);

        if (! empty($filters['term'])) {
            $term = AcademicTerm::query()->with('academicYear:id,name')->find($filters['term']);
            $name = $term === null ? null : "{$term->name}, {$term->academicYear?->name}";

            return $name === null ? $result : $result + ['period' => ['label' => $billed ? "Billed for {$name}" : $name]];
        }

        if (! empty($filters['year'])) {
            $year = AcademicYear::query()->whereKey($filters['year'])->value('name');

            return $year === null ? $result : $result + ['period' => ['label' => $billed ? "Billed in {$year}" : $year]];
        }

        return $result;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(): array
    {
        // Phase 14.1: ids must belong to the current school (another school's id is refused, not quietly ignored).
        $own = fn (string $table) => Rule::exists($table, 'id')->where('school_id', app(SchoolContext::class)->idOrFail());

        return [
            'year' => ['nullable', 'integer', $own('academic_years')],
            'term' => ['nullable', 'integer', $own('academic_terms')],
            'class' => ['nullable', 'integer', $own('school_classes')],
            'category' => ['nullable', 'integer', $own('expense_categories')],
            'status' => ['nullable', 'string', 'max:30'],
            'method' => ['nullable', Rule::in(PaymentMethodType::values())],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'group' => ['nullable', Rule::in(['week', 'month'])],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function labels(array $filters): array
    {
        return collect($filters)->map(fn ($value, $key) => match ($key) {
            'year' => 'Year: '.AcademicYear::query()->whereKey($value)->value('name'),
            'term' => 'Term: '.AcademicTerm::query()->whereKey($value)->value('name'),
            'class' => 'Class: '.SchoolClass::query()->whereKey($value)->value('name'),
            'category' => 'Category: '.ExpenseCategory::query()->whereKey($value)->value('name'),
            'method' => 'Method: '.PaymentMethodType::tryFrom((string) $value)?->label(),
            default => ucfirst($key).': '.str_replace('_', ' ', (string) $value),
        })->values()->all();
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
            'fee-categories' => ['year', 'term', 'class'],
            'collection-trend' => ['year', 'term', 'from', 'to', 'group'],
            'payment-methods' => ['year', 'term', 'from', 'to'],
            'refunds' => ['year', 'term', 'from', 'to', 'status'],
        };
    }
}
