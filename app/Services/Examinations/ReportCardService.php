<?php

namespace App\Services\Examinations;

use App\Enums\Academic\ReportCardStatus;
use App\Enums\Permission;
use App\Models\Academic\SchoolClass;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationPaper;
use App\Models\Examinations\ExaminationResult;
use App\Models\Examinations\ReportCard;
use App\Models\Examinations\ResultPublication;
use App\Models\User;
use App\Services\Academic\AcademicPolicy;
use App\Services\Academic\TeacherScope;
use App\Services\Attendance\AttendanceSummary;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Report cards. Publishing an examination's results creates a draft card per student; class teachers, subject teachers
 * and the head add remarks to drafts; publishing a card freezes everything printed on it (school, student, results,
 * attendance, remarks and grading key) in a snapshot, so later changes never alter a published card. Withdrawing
 * results withdraws the cards; the next publication starts new versions with the earlier remarks carried over.
 */
class ReportCardService
{
    use AuthorizesActions;

    public const REMARK_MAX = 1000;

    public const SUBJECT_REMARK_MAX = 300;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AcademicPolicy $policy,
        private readonly AttendanceSummary $attendance,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function remarkRules(): array
    {
        return [
            'class_teacher_remark' => ['sometimes', 'nullable', 'string', 'max:'.self::REMARK_MAX],
            'head_remark' => ['sometimes', 'nullable', 'string', 'max:'.self::REMARK_MAX],
            'subject_remarks' => ['sometimes', 'array'],
            'subject_remarks.*' => ['nullable', 'string', 'max:'.self::SUBJECT_REMARK_MAX],
        ];
    }

    /** Creates the draft cards of a new publication. Runs inside the publication transaction. */
    public function createDrafts(Examination $examination, ResultPublication $publication): int
    {
        $placements = ExaminationResult::query()->where('result_publication_id', $publication->getKey())
            ->orderBy('id')->get(['student_id', 'student_enrolment_id', 'school_class_id', 'class_stream_id'])
            ->unique('student_id');

        if ($placements->isEmpty()) {
            return 0;
        }

        $previous = ReportCard::query()->where('examination_id', $examination->getKey())
            ->whereIn('student_id', $placements->pluck('student_id')->all())
            ->orderByDesc('version')->get(['student_id', 'version', 'class_teacher_remark', 'class_teacher_remark_by', 'head_remark', 'head_remark_by', 'subject_remarks'])
            ->unique('student_id')->keyBy('student_id');

        $now = now();
        $rows = $placements->map(function ($placement) use ($examination, $publication, $previous, $now) {
            $before = $previous[$placement->student_id] ?? null;

            return [
                'public_id' => (string) Str::ulid(),
                'school_id' => $this->context->idOrFail(),
                'examination_id' => $examination->getKey(),
                'student_id' => $placement->student_id,
                'student_enrolment_id' => $placement->student_enrolment_id,
                'school_class_id' => $placement->school_class_id,
                'class_stream_id' => $placement->class_stream_id,
                'academic_term_id' => $examination->academic_term_id,
                'version' => ($before?->version ?? 0) + 1,
                'status' => ReportCardStatus::Draft->value,
                'class_teacher_remark' => $before?->class_teacher_remark,
                'class_teacher_remark_by' => $before?->class_teacher_remark_by,
                'head_remark' => $before?->head_remark,
                'head_remark_by' => $before?->head_remark_by,
                'subject_remarks' => $before?->subject_remarks ? json_encode($before->subject_remarks) : null,
                'result_publication_id' => $publication->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        })->values();

        foreach ($rows->chunk(200) as $chunk) {
            DB::table('report_cards')->insert($chunk->all());
        }

        return $rows->count();
    }

    /** Withdraws every draft and published card of the examination. Runs inside the withdrawal transaction. */
    public function withdrawForExamination(Examination $examination, string $reason): int
    {
        return ReportCard::query()->where('examination_id', $examination->getKey())
            ->whereIn('status', [ReportCardStatus::Draft->value, ReportCardStatus::Published->value])
            ->update(['status' => ReportCardStatus::Withdrawn->value, 'withdrawn_at' => now(), 'withdrawal_reason' => $reason, 'updated_at' => now()]);
    }

    public function canView(User $actor, ReportCard $card): bool
    {
        if ($this->allows($actor, Permission::ResultsPublish) || $this->allows($actor, Permission::ExaminationsManage)) {
            return true;
        }

        $covers = TeacherScope::for($actor)->covers((int) $card->school_class_id, $card->class_stream_id ? (int) $card->class_stream_id : null, null, true);

        return match ($card->status) {
            ReportCardStatus::Published => $this->allows($actor, Permission::ResultsView) && $covers,
            ReportCardStatus::Draft => $this->allows($actor, Permission::ReportCardsRemark) && $covers,
            ReportCardStatus::Withdrawn => false,
        };
    }

    public function canRemarkAsClassTeacher(User $actor, ReportCard $card): bool
    {
        return $this->allows($actor, Permission::ReportCardsRemark)
            && TeacherScope::for($actor)->isClassTeacher((int) $card->school_class_id, $card->class_stream_id ? (int) $card->class_stream_id : null);
    }

    public function canRemarkAsHead(User $actor): bool
    {
        return $this->allows($actor, Permission::ResultsPublish);
    }

    /**
     * Subject ids of the card the user may write a subject remark for: subjects they teach in the class, or papers whose
     * marks they enter.
     *
     * @return array<int, int>
     */
    public function remarkableSubjects(User $actor, ReportCard $card): array
    {
        if (! $this->allows($actor, Permission::ReportCardsRemark)) {
            return [];
        }

        $scope = TeacherScope::for($actor);
        $staffId = $scope->staff()?->getKey();
        $papers = ExaminationPaper::query()->where('examination_id', $card->examination_id)->where('school_class_id', $card->school_class_id)
            ->where(fn ($q) => $q->whereNull('class_stream_id')->when($card->class_stream_id, fn ($q) => $q->orWhere('class_stream_id', $card->class_stream_id)))
            ->get(['subject_id', 'marks_teacher_id']);

        return $papers->filter(fn ($paper) => ($staffId !== null && (int) $paper->marks_teacher_id === (int) $staffId)
            || $scope->teaches((int) $card->school_class_id, $card->class_stream_id ? (int) $card->class_stream_id : null, (int) $paper->subject_id))
            ->pluck('subject_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * @param  array<string, mixed>  $data  validated with remarkRules()
     */
    public function remark(User $actor, ReportCard $card, array $data): ReportCard
    {
        $fields = [];

        DB::transaction(function () use ($actor, $card, $data, &$fields) {
            $current = ReportCard::query()->whereKey($card->getKey())->lockForUpdate()->firstOrFail();

            if ($current->status !== ReportCardStatus::Draft) {
                throw ValidationException::withMessages(['remark' => 'Only a draft report card can be changed.']);
            }

            if (array_key_exists('class_teacher_remark', $data)) {
                if (! $this->canRemarkAsClassTeacher($actor, $current)) {
                    throw new AuthorizationException('Only the class teacher can write the class teacher remark.');
                }

                $current->forceFill(['class_teacher_remark' => $this->clean($data['class_teacher_remark']), 'class_teacher_remark_by' => $actor->getKey()]);
                $fields[] = 'class_teacher_remark';
            }

            if (array_key_exists('head_remark', $data)) {
                if (! $this->canRemarkAsHead($actor)) {
                    throw new AuthorizationException('Only the head of the school can write the head remark.');
                }

                $current->forceFill(['head_remark' => $this->clean($data['head_remark']), 'head_remark_by' => $actor->getKey()]);
                $fields[] = 'head_remark';
            }

            if (array_key_exists('subject_remarks', $data)) {
                $allowed = $this->remarkableSubjects($actor, $current);
                $onCard = ExaminationResult::query()->where('result_publication_id', $current->result_publication_id)
                    ->where('student_id', $current->student_id)->pluck('subject_id')->map(fn ($id) => (int) $id)->all();
                $remarks = $current->subject_remarks ?? [];

                foreach ((array) $data['subject_remarks'] as $subjectId => $text) {
                    if (! in_array((int) $subjectId, $onCard, true)) {
                        throw ValidationException::withMessages(["subject_remarks.{$subjectId}" => 'This subject is not on the report card.']);
                    }

                    if (! in_array((int) $subjectId, $allowed, true)) {
                        throw new AuthorizationException('You can only write remarks for subjects you teach in this class.');
                    }

                    $remarks[(string) (int) $subjectId] = $this->clean($text);
                }

                $current->forceFill(['subject_remarks' => array_filter($remarks, fn ($text) => $text !== null)]);
                $fields[] = 'subject_remarks';
            }

            $current->save();
        });

        $card->refresh();
        $this->audit->record('report_cards.remarked', $card, ['student_id' => $card->student_id, 'fields' => $fields], actor: $actor);

        return $card;
    }

    /**
     * Publishes the draft cards of the examination's current publication (optionally of one class).
     *
     * @return int cards published
     */
    public function publish(User $actor, Examination $examination, ?SchoolClass $class = null): int
    {
        $this->authorize($actor, Permission::ResultsPublish, 'You do not have permission to publish report cards.');

        $count = DB::transaction(function () use ($actor, $examination, $class) {
            $locked = Examination::query()->whereKey($examination->getKey())->lockForUpdate()->firstOrFail();
            $publication = ResultPublication::query()->where('examination_id', $locked->getKey())->whereNull('withdrawn_at')->first();

            if (! $locked->isPublished() || $publication === null) {
                throw ValidationException::withMessages(['report_cards' => 'Publish the results of this examination first.']);
            }

            $cards = ReportCard::query()->where('examination_id', $locked->getKey())->where('result_publication_id', $publication->getKey())
                ->where('status', ReportCardStatus::Draft->value)
                ->when($class !== null, fn ($q) => $q->where('school_class_id', $class->getKey()))
                ->lockForUpdate()->get();

            if ($cards->isEmpty()) {
                throw ValidationException::withMessages(['report_cards' => 'There are no draft report cards to publish.']);
            }

            $cards->load(['student', 'schoolClass:id,name', 'stream:id,name']);
            $context = $this->context($locked, $publication, $cards);

            foreach ($cards as $card) {
                $card->forceFill([
                    'status' => ReportCardStatus::Published->value,
                    'snapshot' => $this->build($card, $context),
                    'published_at' => now(),
                    'published_by' => $actor->getKey(),
                ])->save();
            }

            return $cards->count();
        });

        $this->audit->record('report_cards.published', $examination, ['count' => $count, 'class' => $class?->name], actor: $actor);

        return $count;
    }

    /** What the card shows: the frozen snapshot once published, otherwise built live (a draft preview). */
    public function content(ReportCard $card): array
    {
        if ($card->status === ReportCardStatus::Published && is_array($card->snapshot)) {
            return $card->snapshot;
        }

        $examination = Examination::query()->findOrFail($card->examination_id);
        $publication = ResultPublication::query()->findOrFail($card->result_publication_id);
        $card->loadMissing(['student', 'schoolClass:id,name', 'stream:id,name']);

        return $this->build($card, $this->context($examination, $publication, collect([$card])));
    }

    /**
     * Everything the cards being built need, loaded once: school, examination, grading key, class averages for
     * positions, and each card's results, term attendance and the names of who wrote the remarks.
     *
     * @param  Collection<int, ReportCard>  $cards
     * @return array<string, mixed>
     */
    private function context(Examination $examination, ResultPublication $publication, Collection $cards): array
    {
        $studentIds = $cards->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $examination->loadMissing(['type:id,name', 'academicYear:id,name', 'term:id,name,start_date,end_date', 'gradingSystem:id,name']);
        $school = $this->context->schoolOrFail()->loadMissing('profile');

        $averages = ExaminationResult::query()->where('result_publication_id', $publication->getKey())
            ->whereNotNull('score')
            ->groupBy('student_id', 'school_class_id')
            ->get(['student_id', 'school_class_id', DB::raw('AVG(score) as average')]);

        $positions = [];

        foreach ($averages->groupBy('school_class_id') as $classId => $rows) {
            $ranked = ResultCalculator::positions($rows->mapWithKeys(fn ($r) => [$r->student_id => number_format((float) $r->average, 2, '.', '')])->all());
            $positions[$classId] = ['ranks' => $ranked, 'size' => $rows->count()];
        }

        return [
            'examination' => $examination,
            'publication' => $publication,
            'school' => [
                'name' => $school->name,
                'motto' => $school->profile?->motto,
                'address' => collect([$school->address_line, $school->city, $school->region])->filter()->implode(', ') ?: null,
                'postalAddress' => $school->profile?->postal_address,
                'phone' => $school->phone,
                'email' => $school->email,
                'primaryColor' => $school->profile?->primary_color,
            ],
            'gradingKey' => GradeResolver::forSystem((int) $examination->grading_system_id)->key(),
            'positions' => $positions,
            'showPositions' => $this->policy->showPositions(),
            'results' => ExaminationResult::query()->where('result_publication_id', $publication->getKey())
                ->whereIn('student_id', $studentIds ?: [0])->with('subject:id,name,code')->get()->groupBy('student_id'),
            'attendance' => $this->attendance->students($studentIds, $examination->term?->start_date?->toDateString(), $examination->term?->end_date?->toDateString(), (int) $examination->academic_term_id),
            'remarkers' => DB::table('users')->whereIn('id', $cards->flatMap(fn ($c) => [$c->class_teacher_remark_by, $c->head_remark_by])->filter()->unique()->all() ?: [0])->pluck('name', 'id'),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function build(ReportCard $card, array $context): array
    {
        /** @var Examination $examination */
        $examination = $context['examination'];
        $results = ($context['results'][$card->student_id] ?? collect())
            ->sortBy(fn (ExaminationResult $r) => $r->subject?->name)->values();
        $remarks = $card->subject_remarks ?? [];
        $showPositions = $context['showPositions'];

        $subjects = $results->map(fn (ExaminationResult $r) => [
            'subject' => $r->subject?->name,
            'code' => $r->subject?->code,
            'components' => collect($r->components)->map(fn ($c) => ['name' => $c['name'], 'max' => $c['max'], 'weight' => $c['weight'], 'status' => $c['status'], 'score' => $c['score']])->all(),
            'score' => $r->score === null ? null : (string) $r->score,
            'complete' => $r->complete,
            'exempt' => $r->exempt,
            'grade' => $r->grade_code,
            'gradeDescription' => $r->grade_description,
            'gradeRemark' => $r->grade_remark,
            'gradePoint' => $r->grade_point === null ? null : (string) $r->grade_point,
            'passed' => $r->is_pass,
            'position' => $showPositions ? $r->subject_position : null,
            'teacherRemark' => $remarks[(string) $r->subject_id] ?? null,
        ])->all();

        $scored = $results->whereNotNull('score');
        $points = $scored->pluck('grade_point');
        $class = $context['positions'][$card->school_class_id] ?? null;
        $term = $examination->term;
        $attendance = $context['attendance'][(int) $card->student_id] ?? $this->attendance->summarise([]);
        $remarkers = $context['remarkers'];

        return [
            'school' => $context['school'],
            'student' => [
                'name' => $card->student?->full_name,
                'admissionNumber' => $card->student?->admission_number,
            ],
            'class' => trim(($card->schoolClass?->name ?? '').' '.($card->stream?->name ?? '')),
            'academicYear' => $examination->academicYear?->name,
            'term' => $term?->name,
            'examination' => $examination->name,
            'examinationType' => $examination->type?->name,
            'gradingSystem' => $examination->gradingSystem?->name,
            'subjects' => $subjects,
            'summary' => [
                'subjects' => $results->count(),
                'graded' => $scored->count(),
                'total' => $scored->isEmpty() ? null : number_format((float) $scored->sum(fn ($r) => (float) $r->score), 2, '.', ''),
                'average' => ResultCalculator::average($scored->pluck('score')->map(fn ($s) => (string) $s)->all()),
                'gradePointAverage' => $scored->isNotEmpty() && $points->every(fn ($p) => $p !== null)
                    ? number_format($points->sum(fn ($p) => (float) $p) / $points->count(), 2, '.', '') : null,
                'passed' => $results->where('is_pass', true)->count(),
                'incomplete' => $results->where('complete', false)->count(),
                'position' => $showPositions && $class ? ($class['ranks'][$card->student_id] ?? null) : null,
                'classSize' => $showPositions && $class ? $class['size'] : null,
            ],
            'attendance' => $attendance,
            'remarks' => [
                'classTeacher' => $card->class_teacher_remark,
                'classTeacherBy' => $card->class_teacher_remark_by ? ($remarkers[$card->class_teacher_remark_by] ?? null) : null,
                'head' => $card->head_remark,
                'headBy' => $card->head_remark_by ? ($remarkers[$card->head_remark_by] ?? null) : null,
            ],
            'gradingKey' => $context['gradingKey'],
            'publication' => ['version' => $context['publication']->version, 'incomplete' => $context['publication']->incomplete],
            'version' => $card->version,
            'generatedAt' => now()->toIso8601String(),
        ];
    }

    private function clean(mixed $text): ?string
    {
        $text = is_string($text) ? trim($text) : null;

        return $text === '' ? null : $text;
    }
}
