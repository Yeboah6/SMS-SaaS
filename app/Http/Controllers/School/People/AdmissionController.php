<?php

namespace App\Http\Controllers\School\People;

use App\Enums\People\StudentStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsPeople;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Services\Students\EnrolmentService;
use App\Services\Students\StudentStatusService;
use App\Services\Subscriptions\CapacityService;
use App\Services\Tenancy\SchoolContext;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Admissions, re-enrolment, class changes and status changes. Capacity is enforced by EnrolmentService. */
class AdmissionController extends Controller
{
    use PresentsPeople;

    public function __construct(private readonly EnrolmentService $enrolments) {}

    public function index(Request $request, CapacityService $capacity, SchoolContext $context): Response
    {
        $search = trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? ''));
        $like = '%'.addcslashes($search, '%_\\').'%';

        $applicants = Student::query()->where('status', StudentStatus::Applicant->value)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)->orWhere('admission_number', 'like', $like)))
            ->latest()->paginate(config('people.per_page'))->withQueryString();

        $recent = StudentEnrolment::query()->with(['student', 'schoolClass', 'stream', 'academicYear'])->latest()->limit(10)->get();

        return Inertia::render('school/admissions/index', [
            'applicants' => PaginatedProps::from($applicants, fn (Student $s) => $this->studentRow($s) + ['createdAt' => $s->created_at?->toIso8601String()]),
            'recent' => $recent->map(fn (StudentEnrolment $e) => [
                'id' => $e->public_id,
                'student' => $e->student?->full_name,
                'studentId' => $e->student?->public_id,
                'admissionNumber' => $e->student?->admission_number,
                'class' => trim(($e->schoolClass?->name ?? '').' '.($e->stream?->name ?? '')),
                'year' => $e->academicYear?->name,
                'status' => $e->status->value,
                'enrolledOn' => $e->enrolled_on?->toDateString(),
            ])->all(),
            'filters' => ['search' => $search],
            'capacity' => $capacity->summary($context->schoolOrFail()),
        ]);
    }

    /** Admits an applicant or re-enrols a former student. */
    public function enrol(Request $request, Student $student): RedirectResponse
    {
        $data = $request->validate([
            'academic_year_id' => ['required', 'integer'],
            'school_class_id' => ['required', 'integer'],
            'class_stream_id' => ['nullable', 'integer'],
            'enrolled_on' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $returning = $student->status !== StudentStatus::Applicant;
        $this->enrolments->enrol($request->user(), $student, $data);

        return back()->with('success', $returning ? "{$student->full_name} has been re-enrolled." : "{$student->full_name} has been admitted.");
    }

    public function changeClass(Request $request, Student $student): RedirectResponse
    {
        $data = $request->validate([
            'school_class_id' => ['required', 'integer'],
            'class_stream_id' => ['nullable', 'integer'],
            'effective_from' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $enrolment = $student->currentEnrolment()->first() ?? throw ValidationException::withMessages(['school_class_id' => 'The student has no active enrolment.']);

        $this->enrolments->changeClass($request->user(), $enrolment, (int) $data['school_class_id'], isset($data['class_stream_id']) ? (int) $data['class_stream_id'] : null, $data['effective_from'] ?? null, $data['reason']);

        return back()->with('success', 'Class changed. The previous class is kept in the history.');
    }

    public function changeStatus(Request $request, Student $student, StudentStatusService $statuses): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(StudentStatus::values())],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'effective_on' => ['nullable', 'date'],
        ]);

        $statuses->change($request->user(), $student, StudentStatus::from($data['status']), $data['reason'], $data['effective_on'] ?? null);

        return back()->with('success', 'Status updated.');
    }
}
