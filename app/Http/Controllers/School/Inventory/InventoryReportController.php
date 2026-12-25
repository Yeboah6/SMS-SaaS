<?php

namespace App\Http\Controllers\School\Inventory;

use App\Enums\Inventory\SaleStatus;
use App\Enums\Inventory\StockMovementType;
use App\Enums\People\RecordStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Models\Inventory\InventoryCategory;
use App\Services\Inventory\InventoryReports;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Inventory reports (inventory.reports.view), computed from the stock ledger, purchases and sales. */
class InventoryReportController extends Controller
{
    use PresentsFinance;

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
        [$filters, $values] = $this->filters($request, [
            'category' => ['nullable', 'integer'],
            'class' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'max:30'],
            'type' => ['nullable', Rule::in(StockMovementType::values())],
            'item' => ['nullable', 'string', 'size:26'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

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
        ]);
    }
}
