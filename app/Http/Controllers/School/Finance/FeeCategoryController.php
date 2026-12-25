<?php

namespace App\Http\Controllers\School\Finance;

use App\Enums\People\RecordStatus;
use App\Http\Controllers\Controller;
use App\Models\Finance\FeeCategory;
use App\Services\Finance\FeeSetupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Fee categories (tuition, ICT, PTA…). Categories are deactivated, never deleted, so billed history keeps its labels. */
class FeeCategoryController extends Controller
{
    public function __construct(private readonly FeeSetupService $setup) {}

    public function index(): Response
    {
        return Inertia::render('school/finance/fee-categories/index', [
            'categories' => FeeCategory::query()->withCount('structures')->orderBy('name')->get()->map(fn (FeeCategory $c) => [
                'id' => $c->getKey(), 'name' => $c->name, 'code' => $c->code, 'description' => $c->description,
                'status' => $c->status->value, 'structures' => $c->structures_count,
            ])->all(),
            'statuses' => RecordStatus::options(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $category = $this->setup->saveCategory($request->user(), $request->validate($this->setup->categoryRules()));

        return back()->with('success', "{$category->name} added.");
    }

    public function update(Request $request, FeeCategory $category): RedirectResponse
    {
        $this->setup->saveCategory($request->user(), $request->validate($this->setup->categoryRules($category)), $category);

        return back()->with('success', 'Fee category saved.');
    }
}
