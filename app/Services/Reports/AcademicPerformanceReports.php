<?php

namespace App\Services\Reports;

use App\Enums\Academic\ExaminationStatus;
use App\Enums\Academic\MarkStatus;
use App\Enums\Academic\ReportCardStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\GradingBand;
use App\Models\Examinations\AssessmentMark;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationResult;
use App\Models\Examinations\ReportCard;
use App\Models\Examinations\ResultPublication;
use App\Models\People\Student;
use App\Services\Examinations\ResultCalculator;
use App\Services\Examinations\ResultsQuery;
use App\Services\Reports\Concerns\BuildsReports;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 14 academic analytics. Only the current (not withdrawn) publication of an examination is read, as on the
 * results pages (ResultsQuery), so nothing unpublished appears. Grades and pass or fail are the ones stored when the
 * results were published, i.e. worked out with that examination's own grading system: nothing is re-graded here.
 * Means, highest, lowest and pass rates come from ResultsQuery::stats(); where many examinations are compared, the
 * same definitions are applied in SQL (mean of the scored results to 2 decimals, pass rate over graded results).
 * Results follow ReportScope: a teacher only sees the classes and streams they teach.
 */
class AcademicPerformanceReports
{
    use BuildsReports;

    public function __construct(private readonly ResultsQuery $results) {}

    /** Published examinations a user can pick, newest first. */
    public function examinationOptions(): array
    {
        return Examination::query()->where('status', ExaminationStatus::Published->value)->with(['term:id,name', 'academicYear:id,name'])
            ->orderByDesc('starts_on')->limit(50)->get()
            ->map(fn (Examination $e) => ['value' => $e->public_id, 'label' => trim($e->name.' · '.$e->term?->name.' '.$e->academicYear?->name)])->all();
    }

    /** One row per published examination of the period: participation, mean, pass rate and report cards. */
    public function examinationSummary(ReportScope $scope, array $filters): array
    {
        $exams = Examination::query()->where('status', ExaminationStatus::Published->value)
            ->when($filters['term'] ?? null, fn ($q, $id) => $q->where('academic_term_id', $id))
            ->when(($filters['year'] ?? null) && empty($filters['term']), fn ($q) => $q->where('academic_year_id', $filters['year']))
            ->with(['term:id,name', 'academicYear:id,name'])->orderByDesc('starts_on')->get();
        $stats = $this->aggregate($scope, $exams->pluck('id')->all(), 'examination_results.examination_id');
        $cards = $scope->classes(ReportCard::query()->whereIn('examination_id', $exams->pluck('id'))->where('status', ReportCardStatus::Published->value))
            ->selectRaw('examination_id, COUNT(*) as total')->groupBy('examination_id')->pluck('total', 'examination_id');
        $publications = ResultPublication::query()->whereIn('examination_id', $exams->pluck('id'))->whereNull('withdrawn_at')->get()->keyBy('examination_id');

        $rows = $exams->map(fn (Examination $e) => [
            'examination' => $e->name, 'term' => trim($e->term?->name.' '.$e->academicYear?->name),
            'students' => (int) ($stats[$e->id]->students ?? 0), 'subjects' => (int) ($stats[$e->id]->subjects ?? 0),
            'mean' => $stats[$e->id]->mean ?? null, 'passRate' => $this->rate((int) ($stats[$e->id]->passed ?? 0), (int) ($stats[$e->id]->graded ?? 0)),
            'incomplete' => (int) ($stats[$e->id]->incomplete ?? 0),
            'publication' => $publications[$e->id] ?? null ? (($publications[$e->id]->incomplete ? 'Published with missing marks' : 'Published').' (v'.$publications[$e->id]->version.')') : 'Not published',
            'cards' => (int) ($cards[$e->id] ?? 0),
        ])->values()->all();
        [$from, $to, $label] = $this->range($filters);

        return [
            'columns' => [$this->col('examination', 'Examination'), $this->col('term', 'Term'), $this->col('students', 'Students', 'number'),
                $this->col('subjects', 'Subjects', 'number'), $this->col('mean', 'Mean score', 'number'), $this->col('passRate', 'Pass rate', 'percent'),
                $this->col('incomplete', 'Incomplete results', 'number'), $this->col('publication', 'Results'), $this->col('cards', 'Report cards published', 'number')],
            'rows' => $rows,
            'period' => $this->period($from, $to, $label),
            'scope' => [$scope->label(), 'Published results only'],
        ];
    }

    /** Per subject of one examination: results, mean, highest, lowest, pass rate. */
    public function subjectPerformance(ReportScope $scope, array $filters): array
    {
        return $this->grouped($scope, $filters, 'subject', fn (ExaminationResult $r) => $r->subject_id, fn ($group) => $group->first()->subject?->name);
    }

    /** Per class and stream of one examination. */
    public function classPerformance(ReportScope $scope, array $filters): array
    {
        return $this->grouped($scope, $filters, 'class', fn (ExaminationResult $r) => $r->school_class_id.'-'.$r->class_stream_id,
            fn ($group) => trim($group->first()->schoolClass?->name.' '.($group->first()->stream?->name ?? '')));
    }

    /** How many results got each grade of the examination's grading system. */
    public function gradeDistribution(ReportScope $scope, array $filters): array
    {
        [$exam, $results] = $this->published($scope, $filters);

        if ($exam === null) {
            return $this->none();
        }

        $results = $results->when($filters['subject'] ?? null, fn ($c, $id) => $c->where('subject_id', (int) $id));
        $counts = $results->whereNotNull('grade_code')->countBy('grade_code');
        $graded = $counts->sum();
        $bands = GradingBand::query()->where('grading_system_id', $exam->grading_system_id)->orderBy('sort_order')->orderByDesc('min_score')->get();
        $rows = $bands->map(fn (GradingBand $b) => [
            'grade' => $b->code, 'description' => $b->description, 'range' => rtrim(rtrim((string) $b->min_score, '0'), '.').' – '.rtrim(rtrim((string) $b->max_score, '0'), '.'),
            'pass' => $b->is_pass ? 'Pass' : 'Fail', 'results' => (int) ($counts[$b->code] ?? 0), 'share' => $this->rate((int) ($counts[$b->code] ?? 0), $graded),
        ])->values();

        foreach ($counts->keys()->diff($bands->pluck('code')) as $code) {
            $rows->push(['grade' => $code, 'description' => 'Grade no longer in the grading system', 'range' => null, 'pass' => null, 'results' => (int) $counts[$code], 'share' => $this->rate((int) $counts[$code], $graded)]);
        }

        return [
            'columns' => [$this->col('grade', 'Grade'), $this->col('description', 'Description'), $this->col('range', 'Score range'), $this->col('pass', 'Counts as'),
                $this->col('results', 'Results', 'number'), $this->col('share', 'Share', 'percent')],
            'rows' => $rows->all(),
            'totals' => ['grade' => 'Total graded', 'results' => $graded],
            'summary' => [['label' => 'Ungraded (incomplete or exempt)', 'value' => (string) ($results->count() - $graded)]],
            ...$this->examContext($scope, $exam),
            'chart' => ['type' => 'bar', 'x' => 'grade', 'series' => [['key' => 'results', 'label' => 'Results']]],
        ];
    }

    /**
     * The best overall averages of one examination. Only shown when the publication is complete, and only students
     * whose every result is complete are ranked, so an incomplete record never produces a misleading position.
     */
    public function topStudents(ReportScope $scope, array $filters): array
    {
        [$exam, $results, $publication] = $this->published($scope, $filters);

        if ($exam === null) {
            return $this->none();
        }

        $columns = [$this->col('rank', 'Position', 'number'), $this->col('name', 'Student'), $this->col('admission', 'Admission no.'),
            $this->col('class', 'Class'), $this->col('subjects', 'Subjects', 'number'), $this->col('mean', 'Average score', 'number')];

        if ($publication->incomplete) {
            return ['columns' => $columns, 'rows' => [], ...$this->examContext($scope, $exam),
                'notes' => ['These results were published with missing marks, so no ranking is shown. Complete the marks and publish again.']];
        }

        $students = $this->perStudent($results);
        $ranked = $students->filter(fn ($s) => $s['incomplete'] === 0 && $s['mean'] !== null)->sortByDesc(fn ($s) => (float) $s['mean'])->values();
        $rows = [];
        $position = 0;
        $previous = null;

        foreach ($ranked as $index => $student) {
            $position = $previous !== null && $student['mean'] === $previous ? $position : $index + 1;
            $previous = $student['mean'];

            if ($position > (int) config('reports.top_students')) {
                break;
            }

            $rows[] = ['rank' => $position] + $student;
        }

        $excluded = $students->count() - $ranked->count();

        return [
            'columns' => $columns,
            'rows' => $this->named($rows),
            ...$this->examContext($scope, $exam),
            'notes' => array_values(array_filter([
                'Average of the student\'s scored subjects in this examination; equal averages share a position.',
                $excluded > 0 ? "{$excluded} student(s) with an incomplete or exempt result are not ranked." : null,
            ])),
        ];
    }

    /** Students who failed several subjects of one examination (pass or fail from the grading system). */
    public function supportNeeded(ReportScope $scope, array $filters, ?array $page): array
    {
        [$exam, $results] = $this->published($scope, $filters);

        if ($exam === null) {
            return $this->none();
        }

        $threshold = max(1, (int) config('reports.support_failed_subjects'));
        $rows = $this->perStudent($results)->filter(fn ($s) => $s['failed'] >= $threshold)
            ->sortBy([fn ($a, $b) => $b['failed'] <=> $a['failed'], fn ($a, $b) => (float) $a['mean'] <=> (float) $b['mean']])->values()->all();

        return [
            'columns' => [$this->col('name', 'Student'), $this->col('admission', 'Admission no.'), $this->col('class', 'Class'),
                $this->col('failed', 'Subjects failed', 'number'), $this->col('subjects', 'Subjects', 'number'), $this->col('mean', 'Average score', 'number'),
                $this->col('incomplete', 'Incomplete', 'number')],
            ...$this->pageArray($this->named($rows), $page),
            ...$this->examContext($scope, $exam),
            'notes' => ["Students who failed at least {$threshold} subjects."],
        ];
    }

    /** Per subject: results expected, complete, incomplete, exempt, and absences recorded in the marks. */
    public function participation(ReportScope $scope, array $filters): array
    {
        [$exam, $results] = $this->published($scope, $filters);

        if ($exam === null) {
            return $this->none();
        }

        $absent = $scope->classes(AssessmentMark::query()->join('examination_papers', 'examination_papers.id', '=', 'assessment_marks.examination_paper_id')
            ->where('assessment_marks.examination_id', $exam->getKey())->where('assessment_marks.status', MarkStatus::Absent->value),
            'examination_papers.school_class_id', 'examination_papers.class_stream_id')
            ->selectRaw('examination_papers.subject_id as subject_id, COUNT(DISTINCT assessment_marks.student_id) as total')->groupBy('examination_papers.subject_id')->pluck('total', 'subject_id');
        $rows = $results->groupBy('subject_id')->map(fn (Collection $group, $subject) => [
            'subject' => $group->first()->subject?->name,
            'results' => $group->count(), 'complete' => $group->where('complete', true)->count(),
            'incomplete' => $group->where('complete', false)->count(), 'exempt' => $group->where('exempt', true)->count(),
            'absent' => (int) ($absent[$subject] ?? 0),
            'rate' => $this->rate($group->where('complete', true)->count(), $group->count()),
        ])->sortBy('subject')->values()->all();

        return [
            'columns' => [$this->col('subject', 'Subject'), $this->col('results', 'Results', 'number'), $this->col('complete', 'Complete', 'number'),
                $this->col('incomplete', 'Incomplete', 'number'), $this->col('exempt', 'Exempt', 'number'), $this->col('absent', 'Absent from a paper', 'number'),
                $this->col('rate', 'Complete', 'percent')],
            'rows' => $rows,
            ...$this->examContext($scope, $exam),
        ];
    }

    /** Every examination of the period with the state of its results and report cards (published or not). */
    public function publication(ReportScope $scope, array $filters): array
    {
        $exams = Examination::query()
            ->when($filters['term'] ?? null, fn ($q, $id) => $q->where('academic_term_id', $id))
            ->when(($filters['year'] ?? null) && empty($filters['term']), fn ($q) => $q->where('academic_year_id', $filters['year']))
            ->with(['term:id,name', 'academicYear:id,name'])->orderByDesc('starts_on')->get();
        $publications = ResultPublication::query()->whereIn('examination_id', $exams->pluck('id'))->orderBy('version')->get()->groupBy('examination_id');
        $cards = $scope->classes(ReportCard::query()->whereIn('examination_id', $exams->pluck('id')))
            ->selectRaw('examination_id, status, COUNT(*) as total')->groupBy('examination_id', 'status')->get()->groupBy('examination_id');

        $rows = $exams->map(function (Examination $e) use ($publications, $cards) {
            $current = ($publications[$e->id] ?? collect())->whereNull('withdrawn_at')->last();
            $card = fn (ReportCardStatus $s) => (int) (($cards[$e->id] ?? collect())->first(fn ($c) => ($c->status instanceof ReportCardStatus ? $c->status : ReportCardStatus::tryFrom((string) $c->status)) === $s)?->total ?? 0);

            return [
                'examination' => $e->name, 'term' => trim($e->term?->name.' '.$e->academicYear?->name), 'status' => $e->status->value,
                'results' => $current ? ($current->incomplete ? 'Published, marks missing' : 'Published') : 'Not published',
                'version' => $current?->version, 'publishedAt' => $current?->published_at?->toIso8601String(),
                'withdrawn' => ($publications[$e->id] ?? collect())->whereNotNull('withdrawn_at')->count(),
                'cardsPublished' => $card(ReportCardStatus::Published), 'cardsDraft' => $card(ReportCardStatus::Draft), 'cardsWithdrawn' => $card(ReportCardStatus::Withdrawn),
            ];
        })->values()->all();
        [$from, $to, $label] = $this->range($filters);

        return [
            'columns' => [$this->col('examination', 'Examination'), $this->col('term', 'Term'), $this->col('status', 'Status', 'status'), $this->col('results', 'Results'),
                $this->col('version', 'Version', 'number'), $this->col('publishedAt', 'Published', 'datetime'), $this->col('withdrawn', 'Withdrawn publications', 'number'),
                $this->col('cardsPublished', 'Report cards published', 'number'), $this->col('cardsDraft', 'Draft cards', 'number'), $this->col('cardsWithdrawn', 'Withdrawn cards', 'number')],
            'rows' => $rows,
            'summary' => [
                ['label' => 'Examinations', 'value' => (string) count($rows)],
                ['label' => 'Results published', 'value' => (string) collect($rows)->where('results', '!=', 'Not published')->count()],
                ['label' => 'Report cards published', 'value' => (string) array_sum(array_column($rows, 'cardsPublished'))],
            ],
            'period' => $this->period($from, $to, $label),
            'scope' => [$scope->label()],
        ];
    }

    /** Each term with published results: examinations, mean and pass rate, to compare terms and years. */
    public function termComparison(ReportScope $scope): array
    {
        $exams = Examination::query()->where('status', ExaminationStatus::Published->value)->get(['id', 'academic_term_id']);
        $byTerm = $exams->groupBy('academic_term_id');
        $stats = $this->aggregate($scope, $exams->pluck('id')->all(), 'examinations.academic_term_id');
        $rows = AcademicTerm::query()->whereIn('id', $byTerm->keys())->with('academicYear:id,name')->orderBy('start_date')->get()
            ->map(fn (AcademicTerm $t) => [
                'term' => trim($t->name.' '.$t->academicYear?->name), 'examinations' => $byTerm[$t->id]->count(),
                'students' => (int) ($stats[$t->id]->students ?? 0), 'mean' => $stats[$t->id]->mean ?? null,
                'passRate' => $this->rate((int) ($stats[$t->id]->passed ?? 0), (int) ($stats[$t->id]->graded ?? 0)),
            ])->values()->all();

        return [
            'columns' => [$this->col('term', 'Term'), $this->col('examinations', 'Published examinations', 'number'), $this->col('students', 'Students', 'number'),
                $this->col('mean', 'Mean score', 'number'), $this->col('passRate', 'Pass rate', 'percent')],
            'rows' => $rows,
            'period' => $this->period(null, null, 'Every term with published results'),
            'scope' => [$scope->label(), 'Published results only'],
            'chart' => ['type' => 'line', 'x' => 'term', 'series' => [['key' => 'mean', 'label' => 'Mean score'], ['key' => 'passRate', 'label' => 'Pass rate (%)']]],
        ];
    }

    /**
     * Per-group statistics of one examination via ResultsQuery::stats().
     */
    private function grouped(ReportScope $scope, array $filters, string $label, callable $key, callable $name): array
    {
        [$exam, $results] = $this->published($scope, $filters);

        if ($exam === null) {
            return $this->none();
        }

        $rows = $results->groupBy($key)->map(function (Collection $group) use ($name) {
            $stats = $this->results->stats($group);

            return ['name' => $name($group), 'results' => $stats['count'], 'mean' => $stats['mean'], 'highest' => $stats['highest'],
                'lowest' => $stats['lowest'], 'passRate' => $stats['passRate'], 'incomplete' => $stats['incomplete']];
        })->sortBy('name')->values()->all();
        $overall = $this->results->stats($results);

        return [
            'columns' => [$this->col('name', $label === 'subject' ? 'Subject' : 'Class / stream'), $this->col('results', 'Results', 'number'),
                $this->col('mean', 'Mean', 'number'), $this->col('highest', 'Highest', 'number'), $this->col('lowest', 'Lowest', 'number'),
                $this->col('passRate', 'Pass rate', 'percent'), $this->col('incomplete', 'Incomplete', 'number')],
            'rows' => $rows,
            'totals' => ['name' => 'All', 'results' => $overall['count'], 'mean' => $overall['mean'], 'highest' => $overall['highest'],
                'lowest' => $overall['lowest'], 'passRate' => $overall['passRate'], 'incomplete' => $overall['incomplete']],
            ...$this->examContext($scope, $exam),
            'chart' => ['type' => 'bar', 'x' => 'name', 'series' => [['key' => 'mean', 'label' => 'Mean score']]],
        ];
    }

    /**
     * The chosen (or latest) published examination, its current publication and the results the user may see.
     *
     * @return array{0: Examination|null, 1: Collection<int, ExaminationResult>, 2: ResultPublication|null}
     */
    private function published(ReportScope $scope, array $filters): array
    {
        $exam = Examination::query()->where('status', ExaminationStatus::Published->value)
            ->when($filters['examination'] ?? null, fn ($q, $id) => $q->where('public_id', $id), fn ($q) => $q->orderByDesc('starts_on')->orderByDesc('id'))
            ->with(['term:id,name', 'academicYear:id,name'])->first();
        $publication = $exam ? $this->results->publication($exam) : null;

        if ($exam === null || $publication === null) {
            return [null, collect(), null];
        }

        $results = $scope->classes(ExaminationResult::query()->where('result_publication_id', $publication->getKey()))
            ->when($filters['class'] ?? null, fn ($q, $id) => $q->where('school_class_id', $id))
            ->when($filters['stream'] ?? null, fn ($q, $id) => $q->where('class_stream_id', $id))
            ->with(['schoolClass:id,name,level', 'stream:id,name', 'subject:id,name'])
            ->get(['id', 'student_id', 'school_class_id', 'class_stream_id', 'subject_id', 'score', 'complete', 'exempt', 'grade_code', 'is_pass']);

        return [$exam, $results, $publication];
    }

    /** Per student of one examination: subjects, failed, incomplete and mean of the scored subjects. */
    private function perStudent(Collection $results): Collection
    {
        return $results->groupBy('student_id')->map(fn (Collection $group, $student) => [
            'studentId' => (int) $student,
            'class' => trim($group->first()->schoolClass?->name.' '.($group->first()->stream?->name ?? '')),
            'subjects' => $group->count(),
            'failed' => $group->where('is_pass', false)->count(),
            'incomplete' => $group->filter(fn ($r) => ! $r->complete || $r->exempt)->count(),
            'mean' => ResultCalculator::average($group->whereNotNull('score')->pluck('score')->map(fn ($s) => (string) $s)->all()),
        ])->values();
    }

    /** Adds names and admission numbers (deleted records included, results outlive them) and drops internal ids. */
    private function named(array $rows): array
    {
        $students = Student::withTrashed()->whereKey(array_column($rows, 'studentId'))->get(['id', 'first_name', 'middle_name', 'last_name', 'admission_number'])->keyBy('id');

        return array_map(function (array $row) use ($students) {
            $student = $students[$row['studentId']] ?? null;
            unset($row['studentId']);

            return ['name' => $student?->full_name, 'admission' => $student?->admission_number] + $row;
        }, $rows);
    }

    /**
     * Mean, pass rate and participation of many examinations in SQL, grouped by $groupBy, over current publications.
     *
     * @return Collection<int|string, object>
     */
    private function aggregate(ReportScope $scope, array $examIds, string $groupBy): Collection
    {
        if ($examIds === []) {
            return collect();
        }

        $query = ExaminationResult::query()
            ->join('result_publications', 'result_publications.id', '=', 'examination_results.result_publication_id')
            ->join('examinations', 'examinations.id', '=', 'examination_results.examination_id')
            ->whereNull('result_publications.withdrawn_at')
            ->whereIn('examination_results.examination_id', $examIds);
        $scope->classes($query, 'examination_results.school_class_id', 'examination_results.class_stream_id');

        return $query->groupBy($groupBy)->get([
            DB::raw("{$groupBy} as group_key"),
            DB::raw('COUNT(DISTINCT examination_results.student_id) as students'),
            DB::raw('COUNT(DISTINCT examination_results.subject_id) as subjects'),
            DB::raw('CAST(ROUND(AVG(examination_results.score), 2) AS DECIMAL(8,2)) as mean'),
            DB::raw('SUM(examination_results.is_pass = 1) as passed'),
            DB::raw('SUM(examination_results.is_pass IS NOT NULL) as graded'),
            DB::raw('SUM(examination_results.complete = 0) as incomplete'),
        ])->keyBy('group_key')->map(function ($row) {
            $row->mean = $row->mean === null ? null : (string) $row->mean;

            return $row;
        });
    }

    private function examContext(ReportScope $scope, Examination $exam): array
    {
        return [
            'period' => $this->period($exam->starts_on?->toDateString(), $exam->ends_on?->toDateString(), trim($exam->name.' · '.$exam->term?->name.' '.$exam->academicYear?->name)),
            'scope' => [$scope->label(), 'Published results only'],
        ];
    }

    private function none(): array
    {
        return ['columns' => [], 'rows' => [], 'period' => null, 'scope' => [], 'notes' => ['No published results yet. Reports appear once an examination\'s results are published.']];
    }
}
