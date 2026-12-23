<?php

namespace App\Http\Controllers\School\Settings;

use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsSchoolConfiguration;
use App\Models\Academic\GradingSystem;
use App\Services\Academic\GradingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The school's own grading scales. */
class GradingSystemController extends Controller
{
    use PresentsSchoolConfiguration;

    public function __construct(private readonly GradingService $grading) {}

    public function index(): Response
    {
        return Inertia::render('school/settings/grading/index', ['systems' => $this->gradingSystems()]);
    }

    public function create(): Response
    {
        return Inertia::render('school/settings/grading/create');
    }

    public function store(Request $request): RedirectResponse
    {
        $system = $this->grading->create($request->user(), $request->validate(GradingService::rules()));

        return redirect($request->input('return_to') === 'onboarding' ? '/school/onboarding/grading' : '/school/settings/grading/'.$system->public_id)
            ->with('success', "{$system->name} created.");
    }

    public function show(GradingSystem $system): Response
    {
        return Inertia::render('school/settings/grading/show', ['system' => $this->gradingSystem($system)]);
    }

    public function edit(GradingSystem $system): Response
    {
        return Inertia::render('school/settings/grading/edit', ['system' => $this->gradingSystem($system)]);
    }

    public function update(Request $request, GradingSystem $system): RedirectResponse
    {
        $this->grading->update($request->user(), $system, $request->validate(GradingService::rules()));

        return redirect('/school/settings/grading/'.$system->public_id)->with('success', 'Grading system saved.');
    }

    public function makeDefault(Request $request, GradingSystem $system): RedirectResponse
    {
        $this->grading->makeDefault($request->user(), $system);

        return back()->with('success', "{$system->name} is now the default grading system.");
    }
}
