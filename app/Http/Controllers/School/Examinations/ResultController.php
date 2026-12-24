<?php

namespace App\Http\Controllers\School\Examinations;

use App\Enums\Academic\ExaminationStatus;
use App\Enums\Academic\ReportCardStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsAcademics;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ReportCard;
use App\Models\Examinations\ResultPublication;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Services\Academic\TeacherScope;
use App\Services\Examinations\ResultPublicationService;
use App\Services\Examinations\ResultsQuery;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Results of an examination by class, subject and overall, and a student's results across examinations. Only the
 * current publication is read; before publication only those who may publish (or run examinations) see the readiness
 * check, never the results of individual students.
 */
class ResultController extends Controller
{
    use PresentsAcademics;

    public function __construct(private readonly ResultsQuery $results, private readonly ResultPublicationService $publications) {}

    public function show(Request $request, Examination $examination): Response
    {
        $data = $request->validate([
            'view' => ['nullable', 'in:summary,class,subject'],
            'class' => ['nullable', 'integer'],
            'stream' => ['nullable', 'integer'],
            'subject' => ['nullable', 'integer'],
        ]);
        $user = $request->user();
        $view = $data['view'] ?? 'summary';
        abort_if($examination->status === ExaminationStatus::Draft && ! $this->publications->canPreview($user), 404);

        $examination->load(['term:id,name', 'academicYear:id,name', 'type:id,name', 'gradingSystem:id,name']);
        $scope = TeacherScope::for($user);
        $publication = $this->results->publication($examination);
        $sheet = null;

        if ($publication !== null) {
            if ($view === 'class' && ! empty($data['class'])) {
                $class = SchoolClass::query()->findOrFail($data['class']);
                $stream = empty($data['stream']) ? null : ClassStream::query()->where('school_class_id', $class->getKey())->findOrFail($data['stream']);
                $sheet = $this->results->classSheet($user, $examination, $class, $stream);
            } elseif ($view === 'subject' && ! empty($data['subject'])) {
                $sheet = $this->results->subjectSheet($user, $examination, Subject::query()->findOrFail($data['subject']));
            } elseif ($view === 'summary') {
                $sheet = $this->results->summary($user, $examination);
            }
        }

        $history = ResultPublication::query()->where('examination_id', $examination->getKey())
            ->with(['publisher:id,name', 'withdrawer:id,name'])->orderByDesc('version')->get();

        return Inertia::render('school/examinations/results', [
            'examination' => [
                'id' => $examination->public_id,
                'name' => $examination->name,
                'term' => $examination->term?->name.' · '.$examination->academicYear?->name,
                'type' => $examination->type?->name,
                'gradingSystem' => $examination->gradingSystem?->name,
                'status' => $examination->status->value,
                'statusLabel' => $examination->status->label(),
            ],
            'view' => $view,
            'filters' => ['class' => (string) ($data['class'] ?? ''), 'stream' => (string) ($data['stream'] ?? ''), 'subject' => (string) ($data['subject'] ?? '')],
            'published' => $publication !== null,
            'sheet' => $sheet,
            'readiness' => $publication === null && $examination->status === ExaminationStatus::Open && $this->publications->canPreview($user)
                ? $this->publications->readiness($user, $examination) : null,
            'history' => $user->hasPermissionTo(Permission::ResultsPublish->value) ? $history->map(fn (ResultPublication $p) => [
                'version' => $p->version,
                'publishedAt' => $p->published_at?->toIso8601String(),
                'publishedBy' => $p->publisher?->name,
                'incomplete' => $p->incomplete,
                'overrideReason' => $p->override_reason,
                'withdrawnAt' => $p->withdrawn_at?->toIso8601String(),
                'withdrawnBy' => $p->withdrawer?->name,
                'withdrawalReason' => $p->withdrawal_reason,
            ])->all() : [],
            'classes' => $this->classOptions($scope),
            'subjects' => $this->subjectOptions(),
            'can' => [
                'publish' => $user->hasPermissionTo(Permission::ResultsPublish->value) && $examination->status === ExaminationStatus::Open,
                'withdraw' => $user->hasPermissionTo(Permission::ResultsPublish->value) && $publication !== null,
                'reportCards' => $publication !== null,
            ],
        ]);
    }

    public function publish(Request $request, Examination $examination): RedirectResponse
    {
        $data = $request->validate(['override_reason' => ['nullable', 'string', 'max:500']]);
        $publication = $this->publications->publish($request->user(), $examination, $data['override_reason'] ?? null);

        return redirect("/school/examinations/{$examination->public_id}/results")
            ->with('success', 'Results published'.($publication->incomplete ? ' (incomplete, with your reason recorded)' : '').'. Draft report cards are ready for remarks.');
    }

    public function withdraw(Request $request, Examination $examination): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->publications->withdraw($request->user(), $examination, $data['reason']);

        return back()->with('success', 'Results withdrawn. Marks can be corrected and the results published again as a new version.');
    }

    /** A student's published results and report cards. */
    public function student(Request $request, Student $student): Response
    {
        $user = $request->user();
        $scope = TeacherScope::for($user);

        if (! $scope->all()) {
            $enrolments = StudentEnrolment::query()->where('student_id', $student->getKey())->get(['school_class_id', 'class_stream_id']);

            if (! $enrolments->contains(fn (StudentEnrolment $e) => $scope->covers((int) $e->school_class_id, $e->class_stream_id ? (int) $e->class_stream_id : null, null, true))) {
                throw new AuthorizationException('You can only see the results of students in classes you teach.');
            }
        }

        $cards = ReportCard::query()->where('student_id', $student->getKey())->where('status', ReportCardStatus::Published->value)
            ->with(['examination:id,public_id,name', 'term:id,name'])->orderByDesc('published_at')->get()
            ->filter(fn (ReportCard $c) => $scope->covers((int) $c->school_class_id, $c->class_stream_id ? (int) $c->class_stream_id : null, null, true))->values();

        return Inertia::render('school/results/student', [
            'student' => ['id' => $student->public_id, 'name' => $student->full_name, 'admissionNumber' => $student->admission_number],
            'examinations' => $this->results->student($user, $student),
            'reportCards' => $cards->map(fn (ReportCard $c) => [
                'id' => $c->public_id,
                'examination' => $c->examination?->name,
                'term' => $c->term?->name,
                'version' => $c->version,
                'publishedAt' => $c->published_at?->toIso8601String(),
            ])->all(),
        ]);
    }
}
