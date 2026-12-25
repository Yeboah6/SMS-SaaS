<?php

namespace App\Http\Controllers\School\Finance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsFinance;
use App\Services\Finance\FinanceDashboard;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The school's finance dashboard (finance.view): its own billing, collection, spending and stock alerts. */
class FinanceDashboardController extends Controller
{
    use PresentsFinance;

    public function __invoke(Request $request, FinanceDashboard $dashboard): Response
    {
        [$filters, $values] = $this->filters($request, [
            'year' => ['nullable', 'integer'],
            'term' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        if ($filters === []) {
            $term = $this->currentTerm();
            $filters = $term ? ['term' => $term->getKey()] : [];
            $values['term'] = $term ? (string) $term->getKey() : '';
        }

        return Inertia::render('school/finance/dashboard', [
            'dashboard' => $dashboard->build($request->user(), $filters),
            'filters' => $values,
            'years' => $this->yearOptions(),
        ]);
    }
}
