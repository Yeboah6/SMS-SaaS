<?php

namespace App\Http\Controllers\School\Examinations;

use App\Http\Controllers\Controller;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationType;
use App\Services\Examinations\ExaminationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** The school's examination types (for example mid-term, end of term, mock). A type in use can only be made inactive. */
class ExaminationTypeController extends Controller
{
    public function __construct(private readonly ExaminationService $examinations) {}

    public function index(): Response
    {
        $used = Examination::query()->groupBy('examination_type_id')->pluck(DB::raw('COUNT(*)'), 'examination_type_id');

        return Inertia::render('school/examinations/types', [
            'types' => ExaminationType::query()->orderBy('name')->get()->map(fn (ExaminationType $t) => [
                'id' => $t->getKey(),
                'name' => $t->name,
                'description' => $t->description,
                'status' => $t->status->value,
                'examinations' => (int) ($used[$t->getKey()] ?? 0),
            ])->values()->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $type = $this->examinations->createType($request->user(), $request->validate(ExaminationService::typeRules()));

        return back()->with('success', "{$type->name} added.");
    }

    public function update(Request $request, ExaminationType $type): RedirectResponse
    {
        $this->examinations->updateType($request->user(), $type, $request->validate(ExaminationService::typeRules()));

        return back()->with('success', 'Examination type saved.');
    }

    public function destroy(Request $request, ExaminationType $type): RedirectResponse
    {
        $this->examinations->deleteType($request->user(), $type);

        return back()->with('success', "{$type->name} deleted.");
    }
}
