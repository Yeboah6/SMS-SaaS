<?php

namespace App\Services\Examinations;

use App\Enums\Permission;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationResult;
use App\Models\Examinations\ResultPublication;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Academic\TeacherScope;
use App\Services\People\AuthorizesActions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/**
 * Read-only views of published results. Only the current (not withdrawn) publication of an examination is ever read,
 * so nothing unpublished can leak through these views. Users without academics.all_classes see only the classes
 * they teach or are class teacher of.
 */
class ResultsQuery
{
    use AuthorizesActions;

    public function publication(Examination $examination): ?ResultPublication
    {
        return ResultPublication::query()->where('examination_id', $examination->getKey())->whereNull('withdrawn_at')->first();
    }

    /**
     * Students by subjects for one class (or stream) of an examination.
     *
     * @return array{subjects: array<int, array{id: int, name: string}>, students: array<int, array<string, mixed>>, stats: array<string, mixed>}|null
     */
    public function classSheet(User $actor, Examination $examination, SchoolClass $class, ?ClassStream $stream = null): ?array
    {
        $this->assertCanView($actor, (int) $class->getKey(), $stream?->getKey());
        $publication = $this->publication($examination);

        if ($publication === null) {
            return null;
        }

        $results = ExaminationResult::query()->where('result_publication_id', $publication->getKey())
            ->where('school_class_id', $class->getKey())
            ->when($stream !== null, fn ($q) => $q->where('class_stream_id', $stream->getKey()))
            ->with(['student:id,public_id,first_name,middle_name,last_name,preferred_name,admission_number', 'subject:id,name,code'])
            ->get();

        $subjects = $results->pluck('subject')->filter()->unique('id')->sortBy('name')
            ->map(fn (Subject $s) => ['id' => (int) $s->getKey(), 'name' => $s->name, 'code' => $s->code])->values()->all();

        $students = $results->groupBy('student_id')->map(function (Collection $rows) {
            $student = $rows->first()->student;
            $scores = $rows->whereNotNull('score')->pluck('score')->map(fn ($s) => (string) $s)->all();

            return [
                'id' => $student?->public_id,
                'name' => $student?->full_name,
                'admissionNumber' => $student?->admission_number,
                'results' => $rows->mapWithKeys(fn (ExaminationResult $r) => [(int) $r->subject_id => $this->present($r)])->all(),
                'average' => ResultCalculator::average($scores),
                'studentId' => (int) $rows->first()->student_id,
            ];
        });

        $positions = ResultCalculator::positions($students->mapWithKeys(fn ($s, $id) => [$id => $s['average']])->all());
        $students = $students->map(fn ($s, $id) => $s + ['position' => $positions[$id] ?? null])
            ->sortBy(fn ($s) => [$s['position'] ?? PHP_INT_MAX, $s['name']])->values()->map(fn ($s) => collect($s)->except('studentId')->all())->all();

        return ['subjects' => $subjects, 'students' => $students, 'stats' => $this->stats($results), 'publication' => $this->describe($publication)];
    }

    /**
     * One subject across the classes of an examination.
     *
     * @return array<string, mixed>|null
     */
    public function subjectSheet(User $actor, Examination $examination, Subject $subject): ?array
    {
        $publication = $this->publication($examination);

        if ($publication === null) {
            return null;
        }

        $scope = TeacherScope::for($actor);
        $classIds = $scope->classIds();
        $results = ExaminationResult::query()->where('result_publication_id', $publication->getKey())
            ->where('subject_id', $subject->getKey())
            ->when($classIds !== null, fn ($q) => $q->whereIn('school_class_id', $classIds ?: [0]))
            ->with(['student:id,public_id,first_name,middle_name,last_name,preferred_name,admission_number', 'schoolClass:id,name,level', 'stream:id,name'])
            ->get()
            ->filter(fn (ExaminationResult $r) => $scope->covers((int) $r->school_class_id, $r->class_stream_id ? (int) $r->class_stream_id : null, null, true));

        $classes = $results->groupBy(fn (ExaminationResult $r) => $r->school_class_id.'-'.($r->class_stream_id ?? 0))
            ->map(fn (Collection $rows) => [
                'class' => trim($rows->first()->schoolClass?->name.' '.($rows->first()->stream?->name ?? '')),
                'level' => $rows->first()->schoolClass?->level,
                'stats' => $this->stats($rows),
                'students' => $rows->sortBy('subject_position')->map(fn (ExaminationResult $r) => [
                    'id' => $r->student?->public_id,
                    'name' => $r->student?->full_name,
                    'admissionNumber' => $r->student?->admission_number,
                ] + $this->present($r))->values()->all(),
            ])->sortBy(fn ($c) => [$c['level'], $c['class']])->values()->all();

        return ['classes' => $classes, 'stats' => $this->stats($results), 'publication' => $this->describe($publication)];
    }

    /**
     * Per class and subject: mean, highest, lowest, pass rate and grade distribution.
     *
     * @return array<string, mixed>|null
     */
    public function summary(User $actor, Examination $examination): ?array
    {
        $publication = $this->publication($examination);

        if ($publication === null) {
            return null;
        }

        $scope = TeacherScope::for($actor);
        $classIds = $scope->classIds();
        $results = ExaminationResult::query()->where('result_publication_id', $publication->getKey())
            ->when($classIds !== null, fn ($q) => $q->whereIn('school_class_id', $classIds ?: [0]))
            ->with(['schoolClass:id,name,level', 'subject:id,name'])
            ->get(['id', 'school_class_id', 'class_stream_id', 'subject_id', 'student_id', 'score', 'complete', 'exempt', 'grade_code', 'is_pass']);

        $rows = $results->groupBy(fn (ExaminationResult $r) => $r->school_class_id.'-'.$r->subject_id)
            ->map(fn (Collection $group) => [
                'class' => $group->first()->schoolClass?->name,
                'classId' => (int) $group->first()->school_class_id,
                'level' => $group->first()->schoolClass?->level,
                'subject' => $group->first()->subject?->name,
                'subjectId' => (int) $group->first()->subject_id,
            ] + $this->stats($group))
            ->sortBy(fn ($r) => [$r['level'], $r['class'], $r['subject']])->values()->all();

        return ['rows' => $rows, 'overall' => $this->stats($results), 'publication' => $this->describe($publication)];
    }

    /**
     * A student's published results across examinations, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function student(User $actor, Student $student): array
    {
        $current = ResultPublication::query()->whereNull('withdrawn_at')->pluck('id');
        $scope = TeacherScope::for($actor);

        $results = ExaminationResult::query()->whereIn('result_publication_id', $current->all() ?: [0])
            ->where('student_id', $student->getKey())
            ->with(['subject:id,name', 'schoolClass:id,name', 'stream:id,name'])
            ->get()
            ->filter(fn (ExaminationResult $r) => $scope->covers((int) $r->school_class_id, $r->class_stream_id ? (int) $r->class_stream_id : null, null, true));

        return $this->byExamination($results);
    }

    /**
     * Phase 12: a student's published results for the parent and student portals. Only current (not withdrawn)
     * publications are read; there is no teacher scope here, so callers must first establish that the viewer is the
     * student or one of the student's linked guardians (PortalAccess). Positions are left out unless the school shows
     * them (academic setting show_positions).
     *
     * @return array<int, array<string, mixed>>
     */
    public function forLearner(Student $student, bool $positions = false): array
    {
        $current = ResultPublication::query()->whereNull('withdrawn_at')->pluck('id');

        $results = ExaminationResult::query()->whereIn('result_publication_id', $current->all() ?: [0])
            ->where('student_id', $student->getKey())
            ->with(['subject:id,name', 'schoolClass:id,name', 'stream:id,name'])
            ->get();

        return array_map(function (array $exam) use ($positions) {
            if (! $positions) {
                $exam['subjects'] = array_map(fn (array $row) => array_merge($row, ['position' => null]), $exam['subjects']);
            }

            return $exam;
        }, $this->byExamination($results));
    }

    /**
     * @param  Collection<int, ExaminationResult>  $results
     * @return array<int, array<string, mixed>>
     */
    private function byExamination(Collection $results): array
    {
        $examinations = Examination::query()->whereIn('id', $results->pluck('examination_id')->unique()->all() ?: [0])
            ->with(['term:id,name', 'academicYear:id,name'])->get()->keyBy('id');

        return $results->groupBy('examination_id')
            ->map(function (Collection $rows, $examinationId) use ($examinations) {
                $examination = $examinations[$examinationId] ?? null;

                return [
                    'id' => $examination?->public_id,
                    'name' => $examination?->name,
                    'term' => $examination?->term?->name,
                    'year' => $examination?->academicYear?->name,
                    'startsOn' => $examination?->starts_on?->toDateString(),
                    'class' => trim($rows->first()->schoolClass?->name.' '.($rows->first()->stream?->name ?? '')),
                    'average' => ResultCalculator::average($rows->whereNotNull('score')->pluck('score')->map(fn ($s) => (string) $s)->all()),
                    'subjects' => $rows->sortBy(fn ($r) => $r->subject?->name)->map(fn (ExaminationResult $r) => ['subject' => $r->subject?->name] + $this->present($r))->values()->all(),
                ];
            })
            ->sortByDesc('startsOn')->values()->all();
    }

    public function canViewClass(User $actor, int $classId, ?int $streamId = null): bool
    {
        return ($this->allows($actor, Permission::ResultsView) || $this->allows($actor, Permission::ResultsPublish))
            && TeacherScope::for($actor)->covers($classId, $streamId, null, true);
    }

    private function assertCanView(User $actor, int $classId, ?int $streamId): void
    {
        if (! $this->canViewClass($actor, $classId, $streamId)) {
            throw new AuthorizationException('You do not have access to the results of this class.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ExaminationResult $result): array
    {
        return [
            'score' => $result->score === null ? null : (string) $result->score,
            'grade' => $result->grade_code,
            'remark' => $result->grade_remark,
            'gradePoint' => $result->grade_point === null ? null : (string) $result->grade_point,
            'passed' => $result->is_pass,
            'complete' => $result->complete,
            'exempt' => $result->exempt,
            'position' => $result->subject_position,
        ];
    }

    /**
     * Count, mean, highest, lowest, pass rate and grade counts of a group of results. Public since Phase 14, so the
     * academic analytics use the same figures as the results pages.
     *
     * @param  Collection<int, ExaminationResult>  $results
     * @return array<string, mixed>
     */
    public function stats(Collection $results): array
    {
        $scored = $results->whereNotNull('score');
        $graded = $results->whereNotNull('is_pass');

        return [
            'count' => $results->count(),
            'scored' => $scored->count(),
            'incomplete' => $results->where('complete', false)->count(),
            'mean' => ResultCalculator::average($scored->pluck('score')->map(fn ($s) => (string) $s)->all()),
            'highest' => $scored->isEmpty() ? null : (string) $scored->max(fn ($r) => (float) $r->score),
            'lowest' => $scored->isEmpty() ? null : (string) $scored->min(fn ($r) => (float) $r->score),
            'passRate' => $graded->isEmpty() ? null : round($graded->where('is_pass', true)->count() * 100 / $graded->count(), 1),
            'grades' => $results->whereNotNull('grade_code')->countBy('grade_code')->sortKeys()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(ResultPublication $publication): array
    {
        return [
            'version' => $publication->version,
            'incomplete' => $publication->incomplete,
            'publishedAt' => $publication->published_at?->toIso8601String(),
        ];
    }
}
