<?php

namespace App\Services\Examinations;

use App\Enums\Academic\MarkStatus;
use App\Models\Examinations\AssessmentComponent;
use App\Models\Examinations\AssessmentMark;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationPaper;
use App\Models\People\StudentEnrolment;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * Computes subject results from marks. For each component: a score counts score / maximum x weight; absent counts as
 * zero; exempt leaves the component out and the remaining weights are scaled up to 100. A missing mark makes the
 * result incomplete (no score, no grade). A student exempt from every component has no score. Final scores are
 * percentages rounded half up to two decimals with exact decimal arithmetic; the grade comes from the examination's
 * grading system.
 */
class ResultCalculator
{
    public function __construct(private readonly ExaminationRoster $roster) {}

    /**
     * Rows are keyed by paper id, then student id: the result from score() plus 'enrolment' and 'position'.
     *
     * @param  Collection<int, ExaminationPaper>|null  $papers  defaults to every paper of the examination
     * @return array{components: Collection<int, AssessmentComponent>, papers: Collection<int, ExaminationPaper>, grades: GradeResolver, rows: array<int, array<int, array<string, mixed>>>}
     */
    public function calculate(Examination $examination, ?Collection $papers = null): array
    {
        $papers ??= ExaminationPaper::query()->where('examination_id', $examination->getKey())
            ->with(['schoolClass:id,name,level', 'stream:id,name', 'subject:id,name,code'])->get();
        $components = AssessmentComponent::query()->where('examination_id', $examination->getKey())->orderBy('sort_order')->get();
        $grades = GradeResolver::forSystem((int) $examination->grading_system_id);
        $rosters = $this->roster->forPapers($examination, $papers);
        $marks = AssessmentMark::query()->where('examination_id', $examination->getKey())
            ->whereIn('examination_paper_id', $papers->map(fn ($paper) => $paper->getKey())->all() ?: [0])
            ->get(['examination_paper_id', 'student_id', 'assessment_component_id', 'score', 'status'])
            ->groupBy(fn (AssessmentMark $m) => $m->examination_paper_id.'-'.$m->student_id);

        $rows = [];

        foreach ($papers as $paper) {
            $rows[$paper->getKey()] = [];

            foreach ($rosters[$paper->getKey()] ?? [] as $enrolment) {
                /** @var StudentEnrolment $enrolment */
                $studentMarks = ($marks[$paper->getKey().'-'.$enrolment->student_id] ?? collect())->keyBy('assessment_component_id');
                $rows[$paper->getKey()][$enrolment->student_id] = ['enrolment' => $enrolment] + $this->score($components, $studentMarks, $grades);
            }

            $positions = self::positions(array_map(fn ($row) => $row['score'], $rows[$paper->getKey()]));

            foreach ($rows[$paper->getKey()] as $studentId => $row) {
                $rows[$paper->getKey()][$studentId]['position'] = $positions[$studentId] ?? null;
            }
        }

        return ['components' => $components, 'papers' => $papers, 'grades' => $grades, 'rows' => $rows];
    }

    /**
     * @param  Collection<int, AssessmentComponent>  $components
     * @param  Collection<int, AssessmentMark>  $marks  keyed by component id
     * @return array{score: string|null, complete: bool, exempt: bool, missing: int, ungraded: bool, grade: array<string, mixed>|null, components: array<int, array<string, mixed>>}
     */
    public function score(Collection $components, Collection $marks, GradeResolver $grades): array
    {
        $weighted = BigDecimal::zero();
        $weights = BigDecimal::zero();
        $missing = 0;
        $parts = [];

        foreach ($components as $component) {
            /** @var AssessmentMark|null $mark */
            $mark = $marks[$component->getKey()] ?? null;
            $parts[] = [
                'id' => $component->getKey(),
                'name' => $component->name,
                'max' => (string) $component->max_score,
                'weight' => (string) $component->weight,
                'status' => $mark?->status->value,
                'score' => $mark?->score === null ? null : (string) $mark->score,
            ];

            if ($mark === null) {
                $missing++;

                continue;
            }

            if ($mark->status === MarkStatus::Exempt) {
                continue;
            }

            $weights = $weights->plus(BigDecimal::of($component->weight));

            if ($mark->status === MarkStatus::Scored) {
                $weighted = $weighted->plus(BigDecimal::of($mark->score)->multipliedBy(BigDecimal::of($component->weight))->dividedBy(BigDecimal::of($component->max_score), 12, RoundingMode::HalfUp));
            }
        }

        if ($missing > 0) {
            return ['score' => null, 'complete' => false, 'exempt' => false, 'missing' => $missing, 'ungraded' => false, 'grade' => null, 'components' => $parts];
        }

        if ($weights->isZero()) {
            return ['score' => null, 'complete' => true, 'exempt' => true, 'missing' => 0, 'ungraded' => false, 'grade' => null, 'components' => $parts];
        }

        $score = (string) $weighted->multipliedBy(100)->dividedBy($weights, 2, RoundingMode::HalfUp);
        $grade = $grades->resolve($score);

        return ['score' => $score, 'complete' => true, 'exempt' => false, 'missing' => 0, 'ungraded' => $grade === null, 'grade' => $grade, 'components' => $parts];
    }

    /**
     * Competition ranking (1, 2, 2, 4) of the given scores, highest first. Null scores are not ranked.
     *
     * @param  array<int, string|null>  $scores  keyed by student id
     * @return array<int, int> student id => position
     */
    public static function positions(array $scores): array
    {
        $ranked = array_filter($scores, fn ($score) => $score !== null);
        uasort($ranked, fn ($a, $b) => BigDecimal::of($b)->compareTo(BigDecimal::of($a)));

        $positions = [];
        $previous = null;
        $position = 0;
        $index = 0;

        foreach ($ranked as $studentId => $score) {
            $index++;

            if ($previous === null || ! BigDecimal::of($score)->isEqualTo(BigDecimal::of($previous))) {
                $position = $index;
            }

            $positions[$studentId] = $position;
            $previous = $score;
        }

        return $positions;
    }

    /** Mean of the given percentages to two decimals, or null when there are none. */
    public static function average(array $scores): ?string
    {
        $scores = array_values(array_filter($scores, fn ($score) => $score !== null));

        if ($scores === []) {
            return null;
        }

        $sum = array_reduce($scores, fn (BigDecimal $carry, $score) => $carry->plus(BigDecimal::of($score)), BigDecimal::zero());

        return (string) $sum->dividedBy(count($scores), 2, RoundingMode::HalfUp);
    }
}
