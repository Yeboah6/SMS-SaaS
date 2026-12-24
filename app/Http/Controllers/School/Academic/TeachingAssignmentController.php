<?php

namespace App\Http\Controllers\School\Academic;

use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsAcademics;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Academic\TeachingAssignment;
use App\Models\People\StaffMember;
use App\Services\Academic\TeachingAssignmentService;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Teaching assignments by teacher, class or subject, with their history. Writes go through TeachingAssignmentService. */
class TeachingAssignmentController extends Controller
{
    use PresentsAcademics;

    public function __construct(private readonly TeachingAssignmentService $assignments) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'view' => ['nullable', Rule::in(['teacher', 'class', 'subject'])],
            'teacher' => ['nullable', 'integer'],
            'class' => ['nullable', 'integer'],
            'subject' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['open', 'ended'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $ended = ($filters['status'] ?? 'open') === 'ended';

        $assignments = TeachingAssignment::query()
            ->when($ended, fn ($q) => $q->whereNotNull('ended_on'), fn ($q) => $q->open())
            ->when($filters['teacher'] ?? null, fn ($q, $id) => $q->where('staff_member_id', $id))
            ->when($filters['class'] ?? null, fn ($q, $id) => $q->where('school_class_id', $id))
            ->when($filters['subject'] ?? null, fn ($q, $id) => $q->where('subject_id', $id))
            ->with(['staffMember:id,public_id,first_name,middle_name,last_name,staff_number,deleted_at', 'schoolClass:id,public_id,name,level', 'stream:id,name', 'subject:id,name'])
            ->when($ended, fn ($q) => $q->orderByDesc('ended_on'))
            ->orderBy('school_class_id')->orderBy('id')
            ->paginate($ended ? 50 : 500)->withQueryString();

        return Inertia::render('school/teaching-assignments/index', [
            'assignments' => PaginatedProps::from($assignments, fn (TeachingAssignment $a) => $this->row($a)),
            'filters' => [
                'view' => $filters['view'] ?? 'teacher',
                'teacher' => (string) ($filters['teacher'] ?? ''),
                'class' => (string) ($filters['class'] ?? ''),
                'subject' => (string) ($filters['subject'] ?? ''),
                'status' => $ended ? 'ended' : 'open',
            ],
            'options' => [
                'teachers' => $this->teacherOptions(),
                'classes' => $this->classOptions(),
                'subjects' => $this->subjectOptions(),
                'classSubjects' => $this->classSubjects(),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'staff_member_id' => ['required', 'integer'],
            'school_class_id' => ['required', 'integer'],
            'class_stream_id' => ['nullable', 'integer'],
            'subject_id' => ['nullable', 'integer'],
        ]);

        $staff = StaffMember::query()->findOrFail($data['staff_member_id']);
        $class = SchoolClass::query()->findOrFail($data['school_class_id']);
        $stream = empty($data['class_stream_id']) ? null : ClassStream::query()->where('school_class_id', $class->getKey())->findOrFail($data['class_stream_id']);
        $subject = empty($data['subject_id']) ? null : Subject::query()->findOrFail($data['subject_id']);

        $this->assignments->assign($request->user(), $staff, $class, $stream, $subject);

        return back()->with('success', 'Assignment added.');
    }

    public function reassign(Request $request, TeachingAssignment $assignment): RedirectResponse
    {
        $data = $request->validate(['staff_member_id' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:255']]);
        $this->assignments->reassign($request->user(), $assignment, StaffMember::query()->findOrFail($data['staff_member_id']), $data['reason'] ?? null);

        return back()->with('success', 'Assignment reassigned. The previous one is kept in the history.');
    }

    public function end(Request $request, TeachingAssignment $assignment): RedirectResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $this->assignments->end($request->user(), $assignment, $data['reason'] ?? null);

        return back()->with('success', 'Assignment ended. It is kept in the history.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(TeachingAssignment $a): array
    {
        return [
            'id' => $a->getKey(),
            'teacher' => $a->staffMember?->full_name,
            'teacherId' => (string) $a->staff_member_id,
            'teacherPublicId' => $a->staffMember?->public_id,
            'staffNumber' => $a->staffMember?->staff_number,
            'class' => $a->schoolClass?->name,
            'classId' => (string) $a->school_class_id,
            'classPublicId' => $a->schoolClass?->public_id,
            'stream' => $a->stream?->name,
            'subject' => $a->subject?->name,
            'subjectId' => $a->subject_id ? (string) $a->subject_id : null,
            'startsOn' => $a->starts_on?->toDateString(),
            'endedOn' => $a->ended_on?->toDateString(),
            'endReason' => $a->end_reason,
        ];
    }
}
