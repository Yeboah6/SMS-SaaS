<?php

namespace App\Http\Controllers\School\Settings;

use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsSchoolConfiguration;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Services\Academic\AcademicCalendarService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Academic years and their terms. Route model binding runs inside the school context, so a year or term of another
 * school is simply not found.
 */
class AcademicYearController extends Controller
{
    use PresentsSchoolConfiguration;

    public function __construct(private readonly AcademicCalendarService $calendar) {}

    public function index(): Response
    {
        return Inertia::render('school/settings/academic-years/index', ['years' => $this->academicYears()]);
    }

    public function create(): Response
    {
        return Inertia::render('school/settings/academic-years/create');
    }

    public function store(Request $request): RedirectResponse
    {
        $year = $this->calendar->create($request->user(), $request->validate(AcademicCalendarService::rules()));

        return $this->redirectAfter($request, '/school/settings/academic-years/'.$year->getKey())->with('success', "{$year->name} created.");
    }

    public function show(AcademicYear $year): Response
    {
        return Inertia::render('school/settings/academic-years/show', ['year' => $this->academicYear($year)]);
    }

    public function edit(AcademicYear $year): Response
    {
        return Inertia::render('school/settings/academic-years/edit', ['year' => $this->academicYear($year)]);
    }

    public function update(Request $request, AcademicYear $year): RedirectResponse
    {
        $this->calendar->update($request->user(), $year, $request->validate(AcademicCalendarService::rules()));

        return redirect('/school/settings/academic-years/'.$year->getKey())->with('success', 'Academic year saved.');
    }

    public function activate(Request $request, AcademicYear $year): RedirectResponse
    {
        $this->calendar->activate($request->user(), $year);

        return back()->with('success', "{$year->name} is now the current academic year.");
    }

    public function close(Request $request, AcademicYear $year): RedirectResponse
    {
        $this->calendar->close($request->user(), $year);

        return back()->with('success', "{$year->name} has been closed.");
    }

    public function activateTerm(Request $request, AcademicTerm $term): RedirectResponse
    {
        $this->calendar->activateTerm($request->user(), $term);

        return back()->with('success', "{$term->name} is now the current term.");
    }

    public function closeTerm(Request $request, AcademicTerm $term): RedirectResponse
    {
        $this->calendar->closeTerm($request->user(), $term);

        return back()->with('success', "{$term->name} has been closed.");
    }

    /** Deletes a planned year that nothing refers to; the service refuses anything that is academic history. */
    public function destroy(Request $request, AcademicYear $year): RedirectResponse
    {
        $name = $year->name;
        $this->calendar->delete($request->user(), $year);

        return redirect('/school/settings/academic-years')->with('success', "{$name} deleted.");
    }

    private function redirectAfter(Request $request, string $default): RedirectResponse
    {
        return redirect($request->input('return_to') === 'onboarding' ? '/school/onboarding/academic' : $default);
    }
}
