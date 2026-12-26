<?php

namespace App\Services\Examinations;

use App\Enums\Academic\ExaminationStatus;
use App\Enums\Academic\PaperMarksStatus;
use App\Enums\Permission;
use App\Jobs\Communication\NotifyResultsPublished;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ResultPublication;
use App\Models\User;
use App\Services\Academic\AcademicPolicy;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Publishing and withdrawing an examination's results. Publication computes every subject result, stores it with
 * the grade of that moment and opens report cards. Results are complete when every paper is submitted and every
 * student has every mark; incomplete results can be published only when the school's academic policy allows it, by
 * someone with results.publish, with a reason that is kept. Withdrawal keeps the publication as history.
 */
class ResultPublicationService
{
    use AuthorizesActions;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly ResultCalculator $calculator,
        private readonly AcademicPolicy $policy,
        private readonly ReportCardService $reportCards,
        private readonly AuditLogger $audit,
    ) {}

    /** Computed (unpublished) results are only for those who publish or run examinations. */
    public function canPreview(User $actor): bool
    {
        return $this->allows($actor, Permission::ResultsPublish) || $this->allows($actor, Permission::ExaminationsManage);
    }

    /**
     * What publishing would do now: per paper, how many results are complete, missing marks or not covered by a grade.
     *
     * @return array<string, mixed>
     */
    public function readiness(User $actor, Examination $examination): array
    {
        if (! $this->canPreview($actor)) {
            throw new AuthorizationException('You do not have permission to see unpublished results.');
        }

        return $this->assess($this->calculator->calculate($examination));
    }

    public function publish(User $actor, Examination $examination, ?string $overrideReason = null): ResultPublication
    {
        $this->authorize($actor, Permission::ResultsPublish, 'You do not have permission to publish results.');
        $this->context->schoolOrFail();

        [$publication, $state, $cards] = DB::transaction(function () use ($actor, $examination, $overrideReason) {
            $locked = Examination::query()->whereKey($examination->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isPublished()) {
                throw ValidationException::withMessages(['publish' => 'These results are already published.']);
            }

            if (! $locked->isOpen()) {
                throw ValidationException::withMessages(['publish' => 'Open marks entry and enter marks before publishing results.']);
            }

            $calculated = $this->calculator->calculate($locked);
            $state = $this->assess($calculated);

            if ($state['results'] === 0) {
                throw ValidationException::withMessages(['publish' => 'There are no results to publish.']);
            }

            if ($state['ungraded'] > 0) {
                throw ValidationException::withMessages(['publish' => "{$state['ungraded']} ".str('score')->plural($state['ungraded'])." (for example {$state['ungradedExample']}) ".($state['ungraded'] === 1 ? 'is' : 'are').' not covered by any grade of the grading system. Fix the grade ranges first.']);
            }

            $incomplete = ! $state['ready'];
            $reason = $overrideReason === null ? null : trim($overrideReason);

            if ($incomplete) {
                if (! $this->policy->publishIncompleteResults()) {
                    throw ValidationException::withMessages(['publish' => 'Results are incomplete: '.$state['problem'].' The school\'s academic policy does not allow publishing incomplete results.']);
                }

                if ($reason === null || mb_strlen($reason) < 10) {
                    throw ValidationException::withMessages(['override_reason' => 'Results are incomplete: '.$state['problem'].' Give a reason (at least 10 characters) to publish them anyway.']);
                }
            }

            $version = (int) ResultPublication::query()->where('examination_id', $locked->getKey())->max('version') + 1;
            $publication = (new ResultPublication)->forceFill([
                'examination_id' => $locked->getKey(),
                'version' => $version,
                'incomplete' => $incomplete,
                'override_reason' => $incomplete ? $reason : null,
                'published_by' => $actor->getKey(),
                'published_at' => now(),
            ]);
            $publication->save();

            $this->storeResults($locked, $publication, $calculated);
            $locked->forceFill(['status' => ExaminationStatus::Published->value])->save();
            $cards = $this->reportCards->createDrafts($locked, $publication);

            return [$publication, $state, $cards];
        });

        $this->audit->record('results.published', $examination, [
            'name' => $examination->name,
            'version' => $publication->version,
            'results' => $state['results'],
            'incomplete' => $publication->incomplete,
            'reason' => $publication->override_reason,
            'report_cards' => $cards,
        ], actor: $actor);

        // Phase 12: tell guardians and students, on the queue.
        NotifyResultsPublished::dispatch($publication->getKey());

        return $publication;
    }

    /** Withdraws the current publication: marks can be corrected again and the report cards are withdrawn. */
    public function withdraw(User $actor, Examination $examination, string $reason): void
    {
        $this->authorize($actor, Permission::ResultsPublish, 'You do not have permission to withdraw results.');
        $reason = trim($reason);

        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of at least 10 characters.']);
        }

        $version = DB::transaction(function () use ($actor, $examination, $reason) {
            $locked = Examination::query()->whereKey($examination->getKey())->lockForUpdate()->firstOrFail();
            $publication = ResultPublication::query()->where('examination_id', $locked->getKey())->whereNull('withdrawn_at')->lockForUpdate()->first();

            if (! $locked->isPublished() || $publication === null) {
                throw ValidationException::withMessages(['reason' => 'These results are not published.']);
            }

            $publication->forceFill(['withdrawn_at' => now(), 'withdrawn_by' => $actor->getKey(), 'withdrawal_reason' => $reason])->save();
            $locked->forceFill(['status' => ExaminationStatus::Open->value])->save();
            $this->reportCards->withdrawForExamination($locked, $reason);

            return $publication->version;
        });

        $this->audit->record('results.withdrawn', $examination, ['name' => $examination->name, 'version' => $version, 'reason' => $reason], actor: $actor);
    }

    /**
     * @param  array{papers: Collection, rows: array<int, array<int, array<string, mixed>>>}  $calculated
     */
    private function storeResults(Examination $examination, ResultPublication $publication, array $calculated): void
    {
        $now = now();
        $rows = [];

        foreach ($calculated['papers'] as $paper) {
            foreach ($calculated['rows'][$paper->getKey()] ?? [] as $studentId => $row) {
                $rows[] = [
                    'school_id' => $this->context->idOrFail(),
                    'result_publication_id' => $publication->getKey(),
                    'examination_id' => $examination->getKey(),
                    'examination_paper_id' => $paper->getKey(),
                    'student_id' => $studentId,
                    'student_enrolment_id' => $row['enrolment']->getKey(),
                    'school_class_id' => $paper->school_class_id,
                    // The student's own stream, unless they have since moved to another class.
                    'class_stream_id' => (int) $row['enrolment']->school_class_id === (int) $paper->school_class_id
                        ? ($row['enrolment']->class_stream_id ?? $paper->class_stream_id) : $paper->class_stream_id,
                    'subject_id' => $paper->subject_id,
                    'score' => $row['score'],
                    'components' => json_encode($row['components']),
                    'complete' => $row['complete'],
                    'exempt' => $row['exempt'],
                    'grade_code' => $row['grade']['code'] ?? null,
                    'grade_description' => $row['grade']['description'] ?? null,
                    'grade_remark' => $row['grade']['remark'] ?? null,
                    'grade_point' => $row['grade']['grade_point'] ?? null,
                    'is_pass' => $row['grade'] === null ? null : $row['grade']['is_pass'],
                    'subject_position' => $row['position'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 300) as $chunk) {
            DB::table('examination_results')->insert($chunk);
        }
    }

    /**
     * @param  array{papers: Collection, rows: array<int, array<int, array<string, mixed>>>}  $calculated
     * @return array<string, mixed>
     */
    private function assess(array $calculated): array
    {
        $papers = [];
        $totals = ['results' => 0, 'complete' => 0, 'incomplete' => 0, 'missingMarks' => 0, 'ungraded' => 0, 'pendingPapers' => 0, 'students' => []];
        $ungradedExample = null;

        foreach ($calculated['papers'] as $paper) {
            $rows = $calculated['rows'][$paper->getKey()] ?? [];
            $complete = count(array_filter($rows, fn ($r) => $r['complete']));
            $ungraded = array_filter($rows, fn ($r) => $r['ungraded']);
            $ungradedExample ??= ($first = reset($ungraded)) ? $first['score'] : null;
            $pending = $paper->marks_status !== PaperMarksStatus::Submitted;

            $papers[] = [
                'id' => $paper->public_id,
                'label' => $paper->label(),
                'submitted' => ! $pending,
                'students' => count($rows),
                'complete' => $complete,
                'incomplete' => count($rows) - $complete,
                'missingMarks' => array_sum(array_column($rows, 'missing')),
                'ungraded' => count($ungraded),
            ];

            $totals['results'] += count($rows);
            $totals['complete'] += $complete;
            $totals['incomplete'] += count($rows) - $complete;
            $totals['missingMarks'] += array_sum(array_column($rows, 'missing'));
            $totals['ungraded'] += count($ungraded);
            $totals['pendingPapers'] += $pending ? 1 : 0;
            $totals['students'] = array_merge($totals['students'], array_keys($rows));
        }

        $problems = [];

        if ($totals['pendingPapers'] > 0) {
            $problems[] = $totals['pendingPapers'].' '.str('paper')->plural($totals['pendingPapers']).' not submitted';
        }

        if ($totals['incomplete'] > 0) {
            $problems[] = $totals['incomplete'].' '.str('result')->plural($totals['incomplete']).' missing marks';
        }

        return [
            'papers' => $papers,
            'results' => $totals['results'],
            'complete' => $totals['complete'],
            'incomplete' => $totals['incomplete'],
            'missingMarks' => $totals['missingMarks'],
            'ungraded' => $totals['ungraded'],
            'ungradedExample' => $ungradedExample,
            'pendingPapers' => $totals['pendingPapers'],
            'students' => count(array_unique($totals['students'])),
            'ready' => $problems === [] && $totals['results'] > 0,
            'problem' => $problems === [] ? null : ucfirst(implode(' and ', $problems)).'.',
            'overrideAllowed' => $this->policy->publishIncompleteResults(),
        ];
    }
}
