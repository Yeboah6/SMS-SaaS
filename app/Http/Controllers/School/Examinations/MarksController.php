<?php

namespace App\Http\Controllers\School\Examinations;

use App\Enums\Academic\MarkStatus;
use App\Enums\Academic\PaperMarksStatus;
use App\Http\Controllers\Controller;
use App\Models\Examinations\AssessmentComponent;
use App\Models\Examinations\AssessmentMark;
use App\Models\Examinations\AssessmentMarkRevision;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationPaper;
use App\Services\Examinations\MarksService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The marks sheet of one paper: every student on the paper against every assessment component. Teachers only reach
 * the papers they teach or were given; the service checks again on every save.
 */
class MarksController extends Controller
{
    public function __construct(private readonly MarksService $marks) {}

    public function show(Request $request, Examination $examination, ExaminationPaper $paper): Response
    {
        $user = $request->user();
        $paper->setRelation('examination', $examination);
        $sheet = $this->marks->sheet($user, $paper);
        $paper->load(['schoolClass:id,name', 'stream:id,name', 'subject:id,name', 'marksTeacher:id,first_name,middle_name,last_name', 'submitter:id,name']);
        $examination->load(['term:id,name', 'academicYear:id,name']);

        $revisions = AssessmentMarkRevision::query()
            ->whereIn('assessment_mark_id', AssessmentMark::query()->where('examination_paper_id', $paper->getKey())->select('id'))
            ->with(['changer:id,name', 'mark:id,student_id,assessment_component_id', 'mark.student:id,first_name,middle_name,last_name', 'mark.component:id,name'])
            ->latest('id')->limit(50)->get();

        $canEnter = $this->marks->canEnter($user, $paper);
        $canCorrect = $this->marks->canCorrect($user, $paper);
        $submitted = $paper->marks_status === PaperMarksStatus::Submitted;

        return Inertia::render('school/examinations/marks', [
            'examination' => [
                'id' => $examination->public_id,
                'name' => $examination->name,
                'term' => $examination->term?->name.' · '.$examination->academicYear?->name,
                'status' => $examination->status->value,
                'statusLabel' => $examination->status->label(),
            ],
            'paper' => [
                'id' => $paper->public_id,
                'label' => $paper->label(),
                'date' => $paper->paper_date?->toDateString(),
                'marksTeacher' => $paper->marksTeacher?->full_name,
                'marksStatus' => $paper->marks_status->value,
                'submittedBy' => $paper->submitter?->name,
                'submittedAt' => $paper->submitted_at?->toIso8601String(),
            ],
            'components' => $sheet['components']->map(fn (AssessmentComponent $c) => [
                'id' => (string) $c->getKey(),
                'name' => $c->name,
                'maxScore' => (string) (float) $c->max_score,
                'weight' => (string) (float) $c->weight,
            ])->values()->all(),
            'students' => $sheet['students']->map(fn (array $row) => [
                'id' => (string) $row['enrolment']->student_id,
                'name' => $row['enrolment']->student?->full_name,
                'admissionNumber' => $row['enrolment']->student?->admission_number,
                'enrolmentStatus' => $row['enrolment']->status->value,
                'marks' => $row['marks']->mapWithKeys(fn (AssessmentMark $m) => [(string) $m->assessment_component_id => [
                    'status' => $m->status->value,
                    'score' => $m->score === null ? '' : (string) (float) $m->score,
                ]])->all(),
            ])->values()->all(),
            'revisions' => $revisions->map(fn (AssessmentMarkRevision $r) => [
                'student' => $r->mark?->student?->full_name,
                'component' => $r->mark?->component?->name,
                'from' => $r->old_status === MarkStatus::Scored ? (string) (float) $r->old_score : $r->old_status->value,
                'to' => $r->new_status === MarkStatus::Scored ? (string) (float) $r->new_score : $r->new_status->value,
                'reason' => $r->reason,
                'by' => $r->changer?->name,
                'at' => $r->created_at?->toIso8601String(),
            ])->all(),
            'can' => [
                'edit' => $examination->isOpen() && ($submitted ? $canCorrect : $canEnter),
                'submit' => $examination->isOpen() && ! $submitted && $canEnter,
                'reopen' => $examination->isOpen() && $submitted && $canCorrect,
                'needsReason' => $submitted,
            ],
        ]);
    }

    public function update(Request $request, Examination $examination, ExaminationPaper $paper): RedirectResponse
    {
        $data = $request->validate([
            'marks' => ['required', 'array', 'max:500'],
            'marks.*' => ['array'],
            'marks.*.*.status' => ['nullable', 'string', 'in:'.implode(',', MarkStatus::values())],
            'marks.*.*.score' => ['nullable'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $this->marks->save($request->user(), $paper, $data['marks'], $data['reason'] ?? null);
        $saved = $result['created'] + $result['changed'];

        return back()->with('success', $saved === 0 ? 'Nothing changed.' : "{$saved} ".str('mark')->plural($saved).' saved.');
    }

    public function submit(Request $request, Examination $examination, ExaminationPaper $paper): RedirectResponse
    {
        $this->marks->submit($request->user(), $paper);

        return back()->with('success', 'Marks submitted.');
    }

    public function reopen(Request $request, Examination $examination, ExaminationPaper $paper): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $this->marks->reopen($request->user(), $paper, $data['reason']);

        return back()->with('success', 'Marks returned for changes.');
    }
}
