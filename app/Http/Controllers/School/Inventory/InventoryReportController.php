<?php

namespace App\Http\Controllers\School\Inventory;

use App\Enums\Inventory\SaleStatus;
use App\Enums\Inventory\StockMovementType;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\ExportsReports;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Academic\SchoolClass;
use App\Models\Inventory\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Services\Inventory\InventoryReports;
use App\Services\Reports\ReportExporter;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Inventory reports (inventory.reports.view), computed from the stock ledger, purchases and sales. */
class InventoryReportController extends Controller
{
    use ExportsReports, PresentsFinance;

    public function index(): Response
    {
        return Inertia::render('school/reports/index', [
            'reports' => collect(InventoryReports::TYPES)->map(fn (array $r, string $key) => ['key' => $key, 'title' => $r[0], 'description' => $r[1]])->values()->all(),
            'base' => '/school/inventory/reports',
            'section' => 'Inventory',
        ]);
    }

    public function show(Request $request, string $report, InventoryReports $reports): Response
    {
        abort_unless(array_key_exists($report, InventoryReports::TYPES), 404);
        [$filters, $values] = $this->filters($request, $this->rules());

        return Inertia::render('school/reports/show', [
            'report' => ['key' => $report, 'title' => InventoryReports::TYPES[$report][0], 'description' => InventoryReports::TYPES[$report][1]],
            'result' => $reports->run($report, $filters),
            'filters' => $values,
            'controls' => match ($report) {
                'current-stock' => ['inventoryCategory', 'status'],
                'movements' => ['from', 'to', 'type'],
                'purchases', 'damaged-lost', 'item-sales' => ['from', 'to'],
                'sales' => ['from', 'to', 'status'],
                'student-purchases' => ['from', 'to', 'class'],
                'out-of-stock' => ['inventoryCategory'],
                'category-performance' => ['from', 'to'],
                default => [],
            },
            'options' => [
                'inventoryCategories' => InventoryCategory::query()->orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->getKey(), 'label' => $c->name])->all(),
                'classes' => $this->classOptions(),
                'types' => StockMovementType::options(),
                'statuses' => match ($report) {
                    'current-stock' => RecordStatus::options(),
                    'sales' => SaleStatus::options(),
                    default => [],
                },
            ],
            'base' => '/school/inventory/reports',
            'section' => 'Inventory',
            'currency' => $reports->currency(),
            'exportFormats' => $request->user()->hasPermissionTo(Permission::ReportsExport->value) ? ReportExporter::FORMATS : [],
            'exportBase' => '/school/inventory/reports',
        ]);
    }

    /** Phase 14: the report as CSV, XLSX or PDF (inventory.reports.view and reports.export), audited. */
    public function export(Request $request, string $report, InventoryReports $reports): HttpResponse
    {
        abort_unless(array_key_exists($report, InventoryReports::TYPES), 404);
        $format = $request->validate(['format' => ['required', Rule::in(ReportExporter::FORMATS)]])['format'];
        [$filters] = $this->filters($request, $this->rules());
        $result = $reports->run($report, $filters) + ['scope' => ['Whole school', 'Stock at weighted average cost']];

        return $this->exportReport($request->user(), 'inventory:'.$report, $format, InventoryReports::TYPES[$report][0], InventoryReports::TYPES[$report][1],
            $result, $filters, $this->labels($filters), $reports->currency());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(): array
    {
        // Phase 14.1: ids must belong to the current school (another school's id is refused, not quietly ignored).
        $school = app(SchoolContext::class)->idOrFail();

        return [
            'category' => ['nullable', 'integer', Rule::exists('inventory_categories', 'id')->where('school_id', $school)],
            'class' => ['nullable', 'integer', Rule::exists('school_classes', 'id')->where('school_id', $school)],
            'status' => ['nullable', 'string', 'max:30'],
            'type' => ['nullable', Rule::in(StockMovementType::values())],
            'item' => ['nullable', 'string', 'size:26', Rule::exists('inventory_items', 'public_id')->where('school_id', $school)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function labels(array $filters): array
    {
        return collect($filters)->map(fn ($value, $key) => match ($key) {
            'category' => 'Category: '.InventoryCategory::query()->whereKey($value)->value('name'),
            'class' => 'Class: '.SchoolClass::query()->whereKey($value)->value('name'),
            'item' => 'Item: '.InventoryItem::query()->where('public_id', $value)->value('name'),
            'type' => 'Movement: '.StockMovementType::tryFrom((string) $value)?->label(),
            default => ucfirst($key).': '.str_replace('_', ' ', (string) $value),
        })->values()->all();
    }
}
