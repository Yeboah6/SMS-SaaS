<?php

namespace App\Services\Examinations;

use App\Enums\Academic\MarkStatus;
use App\Enums\Academic\PaperMarksStatus;
use App\Enums\Permission;
use App\Models\Examinations\AssessmentComponent;
use App\Models\Examinations\AssessmentMark;
use App\Models\Examinations\AssessmentMarkRevision;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationPaper;
use App\Models\People\StudentEnrolment;
use App\Models\User;
use App\Services\Academic\TeacherScope;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Marks entry for one paper. A paper's marks may be entered by its marks teacher, by a teacher whose open teaching
 * assignment covers the class and subject, or by anyone who reaches every class (academics.all_classes) - always with
 * marks.enter. While a paper is pending its marks can be saved repeatedly; every change to an existing mark is kept as
 * a revision. Once submitted, changes need marks.correct and a reason. Nothing changes once results are published.
 */
class MarksService
{
    use AuthorizesActions;

    public function __construct(
        private readonly ExaminationRoster $roster,
        private readonly AuditLogger $audit,
    ) {}

    public function canEnter(User $actor, ExaminationPaper $paper): bool
    {
        if (! $this->allows($actor, Permission::MarksEnter)) {
            return false;
        }

        $scope = TeacherScope::for($actor);

        if ($scope->all()) {
            return true;
        }

        $staff = $scope->staff();

        if ($staff !== null && (int) $paper->marks_teacher_id === (int) $staff->getKey()) {
            return true;
        }

        return $scope->teaches((int) $paper->school_class_id, $paper->class_stream_id ? (int) $paper->class_stream_id : null, (int) $paper->subject_id);
    }

    public function canCorrect(User $actor, ExaminationPaper $paper): bool
    {
        return $this->allows($actor, Permission::MarksCorrect)
            && (TeacherScope::for($actor)->all() || $this->canEnter($actor, $paper));
    }

    /** Examination managers and result publishers see every sheet; teachers see the sheets they may enter. */
    public function canView(User $actor, ExaminationPaper $paper): bool
    {
        return $this->allows($actor, Permission::ExaminationsManage) || $this->allows($actor, Permission::ResultsPublish)
            || $this->canEnter($actor, $paper) || $this->canCorrect($actor, $paper);
    }

    /**
     * The marks sheet: components, and each student on the paper with their marks keyed by component id.
     *
     * @return array{components: Collection<int, AssessmentComponent>, students: Collection<int, array{enrolment: StudentEnrolment, marks: Collection<int, AssessmentMark>}>}
     */
    public function sheet(User $actor, ExaminationPaper $paper): array
    {
        if (! $this->canView($actor, $paper)) {
            throw new AuthorizationException('You do not have access to the marks of this paper.');
        }

        $components = AssessmentComponent::query()->where('examination_id', $paper->examination_id)->orderBy('sort_order')->get();
        $marks = AssessmentMark::query()->where('examination_paper_id', $paper->getKey())->get()->groupBy('student_id');

        $students = $this->roster->forPaper($paper)->map(fn (StudentEnrolment $enrolment) => [
            'enrolment' => $enrolment,
            'marks' => ($marks[$enrolment->student_id] ?? collect())->keyBy('assessment_component_id'),
        ]);

        return ['components' => $components, 'students' => $students];
    }

    /**
     * Saves marks for many students at once. Each value is ['status' => scored|absent|exempt, 'score' => number].
     * A blank value leaves the student's mark as it is; an existing mark cannot be blanked (mark absent or exempt).
     *
     * @param  array<int|string, array<int|string, array{status?: string|null, score?: mixed}>>  $entries  student id => component id => value
     * @return array{created: int, changed: int}
     */
    public function save(User $actor, ExaminationPaper $paper, array $entries, ?string $reason = null): array
    {
        $result = DB::transaction(function () use ($actor, $paper, $entries, $reason) {
            $current = ExaminationPaper::query()->whereKey($paper->getKey())->lockForUpdate()->firstOrFail();
            $examination = Examination::query()->whereKey($current->examination_id)->firstOrFail();
            $correcting = $this->assertEditable($actor, $examination, $current, $reason);

            $components = AssessmentComponent::query()->where('examination_id', $examination->getKey())->get()->keyBy('id');
            $roster = $this->roster->forPapers($examination, collect([$current]))[$current->getKey()]->keyBy('student_id');
            $existing = AssessmentMark::query()->where('examination_paper_id', $current->getKey())->lockForUpdate()->get()
                ->keyBy(fn (AssessmentMark $m) => $m->student_id.'-'.$m->assessment_component_id);

            $errors = [];
            $writes = [];

            foreach ($entries as $studentId => $values) {
                $enrolment = $roster[(int) $studentId] ?? null;

                if ($enrolment === null) {
                    $errors["marks.{$studentId}"] = 'This student does not sit this paper.';

                    continue;
                }

                foreach ((array) $values as $componentId => $value) {
                    $component = $components[(int) $componentId] ?? null;
                    $key = "marks.{$studentId}.{$componentId}";

                    if ($component === null) {
                        $errors[$key] = 'Unknown component.';

                        continue;
                    }

                    $mark = $existing[$studentId.'-'.$componentId] ?? null;
                    [$parsed, $error] = $this->parse((array) $value, $component, $enrolment->student->full_name);

                    if ($error !== null) {
                        $errors[$key] = $error;
                    } elseif ($parsed === null && $mark !== null) {
                        $errors[$key] = "{$enrolment->student->full_name}: the {$component->name} mark cannot be cleared. Mark the student absent or exempt instead.";
                    } elseif ($parsed !== null) {
                        $writes[] = [$enrolment, $component, $mark, $parsed];
                    }
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $created = 0;
            $changed = 0;

            foreach ($writes as [$enrolment, $component, $mark, [$status, $score]]) {
                if ($mark === null) {
                    (new AssessmentMark)->forceFill([
                        'examination_id' => $examination->getKey(),
                        'examination_paper_id' => $current->getKey(),
                        'assessment_component_id' => $component->getKey(),
                        'student_id' => $enrolment->student_id,
                        'student_enrolment_id' => $enrolment->getKey(),
                        'score' => $score,
                        'status' => $status->value,
                        'entered_by' => $actor->getKey(),
                    ])->save();
                    $created++;

                    continue;
                }

                $oldScore = $mark->score === null ? null : (string) BigDecimal::of($mark->score)->toScale(2);

                if ($mark->status === $status && $oldScore === $score) {
                    continue;
                }

                (new AssessmentMarkRevision)->forceFill([
                    'assessment_mark_id' => $mark->getKey(),
                    'old_score' => $oldScore,
                    'old_status' => $mark->status->value,
                    'new_score' => $score,
                    'new_status' => $status->value,
                    'reason' => $reason,
                    'changed_by' => $actor->getKey(),
                    'created_at' => now(),
                ])->save();
                $mark->forceFill(['score' => $score, 'status' => $status->value, 'updated_by' => $actor->getKey()])->save();
                $changed++;
            }

            return ['created' => $created, 'changed' => $changed, 'correcting' => $correcting];
        });

        $paper->loadMissing(['schoolClass:id,name', 'stream:id,name', 'subject:id,name']);
        $this->audit->record($result['correcting'] ? 'marks.corrected' : 'marks.entered', $paper->loadMissing('examination')->examination, [
            'paper' => $paper->label(), 'created' => $result['created'], 'changed' => $result['changed'], 'reason' => $result['correcting'] ? $reason : null,
        ], actor: $actor);

        return ['created' => $result['created'], 'changed' => $result['changed']];
    }

    /** Hands the paper in: every student on it needs a mark (score, absent or exempt) for every component. */
    public function submit(User $actor, ExaminationPaper $paper): ExaminationPaper
    {
        DB::transaction(function () use ($actor, $paper) {
            $current = ExaminationPaper::query()->whereKey($paper->getKey())->lockForUpdate()->firstOrFail();
            $examination = Examination::query()->whereKey($current->examination_id)->firstOrFail();

            if (! $this->canEnter($actor, $current)) {
                throw new AuthorizationException('You do not have permission to enter marks for this paper.');
            }

            if (! $examination->isOpen()) {
                throw ValidationException::withMessages(['paper' => 'Marks entry is not open for this examination.']);
            }

            if ($current->marks_status === PaperMarksStatus::Submitted) {
                throw ValidationException::withMessages(['paper' => 'These marks have already been submitted.']);
            }

            $missing = $this->missing($examination, $current);

            if ($missing > 0) {
                throw ValidationException::withMessages(['paper' => "{$missing} ".str('mark')->plural($missing).' still missing. Enter a score, or mark the student absent or exempt.']);
            }

            $current->forceFill(['marks_status' => PaperMarksStatus::Submitted->value, 'submitted_at' => now(), 'submitted_by' => $actor->getKey()])->save();
        });

        $paper->refresh()->loadMissing(['schoolClass:id,name', 'stream:id,name', 'subject:id,name']);
        $this->audit->record('marks.submitted', $paper->loadMissing('examination')->examination, ['paper' => $paper->label()], actor: $actor);

        return $paper;
    }

    /** Returns submitted marks to the teacher (pending) so they can be changed without a correction for each mark. */
    public function reopen(User $actor, ExaminationPaper $paper, string $reason): ExaminationPaper
    {
        if (mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of at least 5 characters.']);
        }

        DB::transaction(function () use ($actor, $paper) {
            $current = ExaminationPaper::query()->whereKey($paper->getKey())->lockForUpdate()->firstOrFail();
            $examination = Examination::query()->whereKey($current->examination_id)->firstOrFail();

            if (! $this->canCorrect($actor, $current)) {
                throw new AuthorizationException('You do not have permission to correct marks of this paper.');
            }

            if (! $examination->isOpen() || $current->marks_status !== PaperMarksStatus::Submitted) {
                throw ValidationException::withMessages(['paper' => 'Only submitted marks of an examination open for marks entry can be reopened.']);
            }

            $current->forceFill(['marks_status' => PaperMarksStatus::Pending->value, 'submitted_at' => null, 'submitted_by' => null])->save();
        });

        $paper->refresh()->loadMissing(['schoolClass:id,name', 'stream:id,name', 'subject:id,name']);
        $this->audit->record('marks.reopened', $paper->loadMissing('examination')->examination, ['paper' => $paper->label(), 'reason' => trim($reason)], actor: $actor);

        return $paper;
    }

    /**
     * Marks entered and expected per paper of the examination (for progress bars).
     *
     * @return array<int, array{expected: int, entered: int}>
     */
    public function progress(Examination $examination, Collection $papers): array
    {
        $components = AssessmentComponent::query()->where('examination_id', $examination->getKey())->count();
        $rosters = $this->roster->forPapers($examination, $papers);
        $entered = DB::table('assessment_marks')->where('examination_id', $examination->getKey())
            ->groupBy('examination_paper_id')->pluck(DB::raw('COUNT(*)'), 'examination_paper_id');

        $progress = [];

        foreach ($papers as $paper) {
            $progress[$paper->getKey()] = ['expected' => ($rosters[$paper->getKey()] ?? collect())->count() * $components, 'entered' => (int) ($entered[$paper->getKey()] ?? 0)];
        }

        return $progress;
    }

    private function missing(Examination $examination, ExaminationPaper $paper): int
    {
        $progress = $this->progress($examination, collect([$paper]))[$paper->getKey()];

        return max(0, $progress['expected'] - $progress['entered']);
    }

    /** @return bool true when the save is a correction of submitted marks */
    private function assertEditable(User $actor, Examination $examination, ExaminationPaper $paper, ?string $reason): bool
    {
        if ($examination->isPublished()) {
            throw ValidationException::withMessages(['marks' => 'Results of this examination are published. They must be withdrawn before marks can change.']);
        }

        if (! $examination->isOpen()) {
            throw ValidationException::withMessages(['marks' => 'Marks entry has not been opened for this examination.']);
        }

        if ($paper->marks_status !== PaperMarksStatus::Submitted) {
            if (! $this->canEnter($actor, $paper)) {
                throw new AuthorizationException('You do not have permission to enter marks for this paper.');
            }

            return false;
        }

        if (! $this->canCorrect($actor, $paper)) {
            throw new AuthorizationException('These marks have been submitted. Changing them needs permission to correct marks.');
        }

        if ($reason === null || mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => 'Give a reason for correcting submitted marks (at least 5 characters).']);
        }

        return true;
    }

    /**
     * @param  array{status?: string|null, score?: mixed}  $value
     * @return array{0: array{0: MarkStatus, 1: string|null}|null, 1: string|null} [parsed, error]
     */
    private function parse(array $value, AssessmentComponent $component, string $name): array
    {
        $status = $value['status'] ?? null;
        $score = $value['score'] ?? null;
        $score = is_string($score) ? trim($score) : $score;

        if (($status === null || $status === '') && ($score === null || $score === '')) {
            return [null, null];
        }

        $status = MarkStatus::tryFrom((string) ($status ?: MarkStatus::Scored->value));

        if ($status === null) {
            return [null, "{$name}: choose scored, absent or exempt."];
        }

        if ($status !== MarkStatus::Scored) {
            return [[$status, null], null];
        }

        if ($score === null || $score === '' || ! is_numeric($score)) {
            return [null, "{$name}: enter a {$component->name} score."];
        }

        try {
            $decimal = BigDecimal::of((string) $score);
        } catch (MathException) {
            return [null, "{$name}: enter a valid number."];
        }

        $max = BigDecimal::of($component->max_score);

        if ($decimal->isNegative() || $decimal->isGreaterThan($max)) {
            return [null, "{$name}: {$component->name} must be between 0 and ".$max->strippedOfTrailingZeros().'.'];
        }

        if ($decimal->getScale() > 2 && ! $decimal->isEqualTo($decimal->toScale(2, RoundingMode::Down))) {
            return [null, "{$name}: use at most two decimal places."];
        }

        return [[MarkStatus::Scored, (string) $decimal->toScale(2, RoundingMode::Down)], null];
    }
}
