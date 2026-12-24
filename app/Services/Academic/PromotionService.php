<?php

namespace App\Services\Academic;

use App\Enums\Academic\PromotionDecision;
use App\Enums\AcademicStatus;
use App\Enums\People\EnrolmentStatus;
use App\Enums\People\RecordStatus;
use App\Enums\People\StudentStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\ClassStream;
use App\Models\Academic\PromotionBatch;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\StudentPromotion;
use App\Models\People\StudentEnrolment;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Attendance\AttendanceSummary;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Students\EnrolmentService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Year-end promotion. The preview lists every active enrolment of the year that is ending with a proposed decision:
 * promote to the next class (by class level), graduate from the final class, or - for students the school's academic
 * policy flags (suspended, below the minimum average or attendance) - leave out for a manual decision. Confirming
 * applies every decision in one transaction under the school lock: if any student cannot be moved, nobody is.
 *
 * Enrolments are written only by EnrolmentService. Promotion and repeating keep the number of active students
 * unchanged, so they never touch subscription capacity; graduation frees a place.
 */
class PromotionService
{
    use AuthorizesActions;

    public const MAX_STUDENTS = 2000;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly EnrolmentService $enrolments,
        private readonly AcademicPolicy $policy,
        private readonly AttendanceSummary $attendance,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'from_academic_year_id' => ['required', 'integer'],
            'to_academic_year_id' => ['required', 'integer', 'different:from_academic_year_id'],
            'school_class_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
            'decisions' => ['required', 'array', 'min:1', 'max:'.self::MAX_STUDENTS],
            'decisions.*.enrolment' => ['required', 'string', 'size:26', 'distinct'],
            'decisions.*.decision' => ['required', Rule::enum(PromotionDecision::class)],
            'decisions.*.school_class_id' => ['nullable', 'integer'],
            'decisions.*.class_stream_id' => ['nullable', 'integer'],
            'decisions.*.reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array{from: AcademicYear, to: AcademicYear, students: array<int, array<string, mixed>>, classes: array<int, array<string, mixed>>, policy: array<string, int|null>}
     */
    public function preview(User $actor, AcademicYear $from, AcademicYear $to, ?SchoolClass $class = null, ?ClassStream $stream = null): array
    {
        $this->authorize($actor, Permission::StudentsPromote, 'You do not have permission to promote students.');
        $this->assertYears($from, $to);

        $enrolments = StudentEnrolment::query()->active()->where('academic_year_id', $from->getKey())
            ->when($class !== null, fn ($q) => $q->where('school_class_id', $class->getKey()))
            ->when($stream !== null, fn ($q) => $q->where('class_stream_id', $stream->getKey()))
            ->with(['student:id,public_id,first_name,middle_name,last_name,admission_number,status,deleted_at', 'schoolClass:id,name,level', 'stream:id,name'])
            ->get();

        $classes = $this->classes();
        $studentIds = $enrolments->pluck('student_id')->map(fn ($id) => (int) $id)->all();
        $alreadyThere = StudentEnrolment::query()->where('academic_year_id', $to->getKey())->whereIn('student_id', $studentIds ?: [0])->pluck('student_id')->flip();
        $averages = $this->averages($from, $studentIds);
        $attendance = $this->attendance->students($studentIds, $from->start_date->toDateString(), $from->end_date->toDateString());
        $minAverage = $this->policy->promotionMinimumAverage();
        $minAttendance = $this->policy->promotionMinimumAttendance();

        $students = $enrolments->map(function (StudentEnrolment $e) use ($classes, $alreadyThere, $averages, $attendance, $minAverage, $minAttendance) {
            $average = $averages[$e->student_id] ?? null;
            $rate = $attendance[$e->student_id]['rate'] ?? null;
            $flags = [];

            if ($e->student->status === StudentStatus::Suspended) {
                $flags[] = 'Suspended';
            }

            if ($minAverage !== null && $average !== null && (float) $average < $minAverage) {
                $flags[] = "Average {$average}% is below the minimum of {$minAverage}%";
            }

            if ($minAttendance !== null && $rate !== null && $rate < $minAttendance) {
                $flags[] = "Attendance {$rate}% is below the minimum of {$minAttendance}%";
            }

            $eligible = ! isset($alreadyThere[$e->student_id]);
            [$next, $nextStream] = $this->target($classes, $e);

            $decision = match (true) {
                ! $eligible, $flags !== [] => PromotionDecision::Excluded,
                $next === null => PromotionDecision::Graduated,
                default => PromotionDecision::Promoted,
            };

            return [
                'enrolment' => $e->public_id,
                'studentId' => $e->student->public_id,
                'name' => $e->student->full_name,
                'admissionNumber' => $e->student->admission_number,
                'class' => $e->schoolClass?->name,
                'classId' => (int) $e->school_class_id,
                'stream' => $e->stream?->name,
                'streamId' => $e->class_stream_id ? (int) $e->class_stream_id : null,
                'average' => $average,
                'attendance' => $rate,
                'eligible' => $eligible,
                'ineligibleReason' => $eligible ? null : 'Already enrolled in the target year.',
                'flags' => $flags,
                'decision' => $decision->value,
                'targetClassId' => $next?->getKey(),
                'targetStreamId' => $nextStream?->getKey(),
            ];
        })->sortBy(fn ($s) => [$s['class'], $s['stream'], $s['name']])->values()->all();

        return [
            'from' => $from,
            'to' => $to,
            'students' => $students,
            'classes' => $classes->map(fn (SchoolClass $c) => [
                'id' => (int) $c->getKey(), 'name' => $c->name, 'level' => $c->level,
                'streams' => $c->streams->map(fn (ClassStream $s) => ['id' => (int) $s->getKey(), 'name' => $s->name])->values()->all(),
            ])->values()->all(),
            'policy' => ['minimumAverage' => $minAverage, 'minimumAttendance' => $minAttendance],
        ];
    }

    /**
     * Applies the decisions. Every decision is checked; if any fails, nothing is saved and every problem is reported.
     *
     * @param  array<string, mixed>  $data  validated with rules()
     */
    public function promote(User $actor, array $data): PromotionBatch
    {
        $this->authorize($actor, Permission::StudentsPromote, 'You do not have permission to promote students.');

        $from = AcademicYear::query()->find($data['from_academic_year_id']);
        $to = AcademicYear::query()->find($data['to_academic_year_id']);

        if ($from === null || $to === null) {
            throw ValidationException::withMessages(['to_academic_year_id' => 'Choose academic years of this school.']);
        }

        $this->assertYears($from, $to);
        $sourceClass = empty($data['school_class_id']) ? null : SchoolClass::query()->findOrFail($data['school_class_id']);

        [$batch, $outcomes] = $this->enrolments->underSchoolLock(function (School $school) use ($actor, $data, $from, $to, $sourceClass) {
            $decisions = array_values($data['decisions']);
            $enrolments = StudentEnrolment::query()->whereIn('public_id', array_column($decisions, 'enrolment'))
                ->with(['student:id,public_id,first_name,middle_name,last_name,admission_number,status,deleted_at', 'schoolClass:id,name,level', 'stream:id,name'])
                ->lockForUpdate()->get()->keyBy('public_id');
            $classes = $this->classes()->keyBy('id');
            $alreadyThere = StudentEnrolment::query()->where('academic_year_id', $to->getKey())
                ->whereIn('student_id', $enrolments->pluck('student_id')->all() ?: [0])->pluck('student_id')->flip();

            $batch = (new PromotionBatch)->forceFill([
                'from_academic_year_id' => $from->getKey(),
                'to_academic_year_id' => $to->getKey(),
                'from_school_class_id' => $sourceClass?->getKey(),
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                'performed_by' => $actor->getKey(),
                'performed_at' => now(),
            ]);
            $batch->save();

            $errors = [];
            $outcomes = [];
            $counts = ['promoted' => 0, 'repeated' => 0, 'graduated' => 0, 'excluded' => 0];
            $exclusions = [];

            foreach ($decisions as $i => $row) {
                $enrolment = $enrolments[$row['enrolment']] ?? null;
                $decision = PromotionDecision::from($row['decision']);
                $reason = isset($row['reason']) && trim((string) $row['reason']) !== '' ? trim((string) $row['reason']) : null;

                if ($enrolment === null || (int) $enrolment->academic_year_id !== (int) $from->getKey() || $enrolment->status !== EnrolmentStatus::Active) {
                    $errors["decisions.{$i}.enrolment"] = 'This student is no longer enrolled in '.$from->name.'. Refresh the preview.';

                    continue;
                }

                $name = $enrolment->student->full_name;

                if ($sourceClass !== null && (int) $enrolment->school_class_id !== (int) $sourceClass->getKey()) {
                    $errors["decisions.{$i}.enrolment"] = "{$name} is not in {$sourceClass->name}.";

                    continue;
                }

                if ($decision === PromotionDecision::Excluded) {
                    $counts['excluded']++;
                    $exclusions[] = ['student' => $enrolment->student->public_id, 'name' => $name, 'class' => $enrolment->schoolClass?->name, 'reason' => $reason];

                    continue;
                }

                if (isset($alreadyThere[$enrolment->student_id])) {
                    $errors["decisions.{$i}.decision"] = "{$name} is already enrolled in {$to->name}.";

                    continue;
                }

                try {
                    $outcomes[] = $this->apply($actor, $batch, $enrolment, $decision, $row, $to, $classes, $reason);
                    $counts[$decision->value]++;
                } catch (ValidationException $e) {
                    $errors["decisions.{$i}.decision"] = "{$name}: ".collect($e->errors())->flatten()->first();
                }
            }

            if ($errors !== []) {
                // Nothing is saved: the exception rolls back the whole transaction.
                throw ValidationException::withMessages($errors);
            }

            $batch->forceFill([
                'promoted_count' => $counts['promoted'],
                'repeated_count' => $counts['repeated'],
                'graduated_count' => $counts['graduated'],
                'excluded_count' => $counts['excluded'],
                'exclusions' => $exclusions ?: null,
            ])->save();

            return [$batch, $outcomes];
        });

        foreach ($outcomes as $outcome) {
            $this->audit->record('students.'.$outcome['decision'], $outcome['student'], [
                'from' => $outcome['from'], 'to' => $outcome['to'], 'academic_year' => $to->name, 'reason' => $outcome['reason'], 'batch' => $batch->public_id,
            ], actor: $actor);
        }

        $this->audit->record('promotions.completed', $batch, [
            'from' => $from->name, 'to' => $to->name, 'class' => $sourceClass?->name,
            'promoted' => $batch->promoted_count, 'repeated' => $batch->repeated_count, 'graduated' => $batch->graduated_count, 'excluded' => $batch->excluded_count,
        ], actor: $actor);

        return $batch->refresh();
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Collection<int, SchoolClass>  $classes  active classes keyed by id
     * @return array<string, mixed>
     */
    private function apply(User $actor, PromotionBatch $batch, StudentEnrolment $enrolment, PromotionDecision $decision, array $row, AcademicYear $to, Collection $classes, ?string $reason): array
    {
        $fromLabel = trim(($enrolment->schoolClass?->name ?? '').' '.($enrolment->stream?->name ?? ''));
        $targetClass = null;
        $targetStream = null;
        $next = null;

        if ($decision === PromotionDecision::Graduated) {
            $this->enrolments->graduateLocked($actor, $enrolment, $reason ?? 'Graduated');
        } else {
            $targetClass = $decision === PromotionDecision::Repeated
                ? ($classes[$enrolment->school_class_id] ?? null)
                : (empty($row['school_class_id']) ? null : ($classes[(int) $row['school_class_id']] ?? null));

            if ($targetClass === null) {
                throw ValidationException::withMessages(['school_class_id' => $decision === PromotionDecision::Repeated ? 'The class is no longer active.' : 'Choose the class to promote to.']);
            }

            if ($decision === PromotionDecision::Promoted && (int) $targetClass->getKey() === (int) $enrolment->school_class_id) {
                throw ValidationException::withMessages(['school_class_id' => 'Promotion needs a different class. Choose "Repeat class" to stay in the same class.']);
            }

            $targetStream = empty($row['class_stream_id']) ? $this->matchingStream($targetClass, $enrolment) : $targetClass->streams->firstWhere('id', (int) $row['class_stream_id']);

            if (! empty($row['class_stream_id']) && $targetStream === null) {
                throw ValidationException::withMessages(['class_stream_id' => "Choose a stream of {$targetClass->name}."]);
            }

            $next = $this->enrolments->progressLocked($actor, $enrolment, $to, $targetClass, $targetStream, $reason ?? ($decision === PromotionDecision::Repeated ? 'Repeating the class' : 'Promotion'));
        }

        (new StudentPromotion)->forceFill([
            'promotion_batch_id' => $batch->getKey(),
            'student_id' => $enrolment->student_id,
            'from_enrolment_id' => $enrolment->getKey(),
            'to_enrolment_id' => $next?->getKey(),
            'decision' => $decision->value,
            'from_school_class_id' => $enrolment->school_class_id,
            'from_class_stream_id' => $enrolment->class_stream_id,
            'to_school_class_id' => $targetClass?->getKey(),
            'to_class_stream_id' => $targetStream?->getKey(),
            'reason' => $reason,
            'decided_by' => $actor->getKey(),
        ])->save();

        return [
            'decision' => $decision->value,
            'student' => $enrolment->student,
            'from' => $fromLabel,
            'to' => $targetClass ? trim($targetClass->name.' '.($targetStream?->name ?? '')) : null,
            'reason' => $reason,
        ];
    }

    private function assertYears(AcademicYear $from, AcademicYear $to): void
    {
        if ((int) $from->getKey() === (int) $to->getKey()) {
            throw ValidationException::withMessages(['to_academic_year_id' => 'Choose a different academic year to promote into.']);
        }

        if (! $to->start_date->gt($from->start_date)) {
            throw ValidationException::withMessages(['to_academic_year_id' => "{$to->name} must come after {$from->name}."]);
        }

        if ($to->status === AcademicStatus::Closed) {
            throw ValidationException::withMessages(['to_academic_year_id' => "{$to->name} is closed."]);
        }
    }

    /**
     * @return Collection<int, SchoolClass> active classes with active streams, ordered by level
     */
    private function classes(): Collection
    {
        return SchoolClass::query()->where('status', RecordStatus::Active->value)
            ->with(['streams' => fn ($q) => $q->where('status', RecordStatus::Active->value)->orderBy('name')])
            ->orderBy('level')->orderBy('name')->get();
    }

    /**
     * The proposed next class: the first active class with a higher level. Null means the student is in the final class.
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @return array{0: SchoolClass|null, 1: ClassStream|null}
     */
    private function target(Collection $classes, StudentEnrolment $enrolment): array
    {
        $level = (int) ($enrolment->schoolClass?->level ?? 0);
        $next = $classes->first(fn (SchoolClass $c) => (int) $c->level > $level);

        return [$next, $next ? $this->matchingStream($next, $enrolment) : null];
    }

    /** The stream of the same name in the new class, or its only stream. */
    private function matchingStream(SchoolClass $class, StudentEnrolment $enrolment): ?ClassStream
    {
        $streams = $class->streams;

        if ($streams->isEmpty()) {
            return null;
        }

        $name = $enrolment->stream?->name;

        return ($name ? $streams->first(fn (ClassStream $s) => mb_strtolower($s->name) === mb_strtolower($name)) : null)
            ?? ($streams->count() === 1 ? $streams->first() : null);
    }

    /**
     * Average of each student's published subject scores in the year (null when they have none).
     *
     * @param  array<int, int>  $studentIds
     * @return array<int, string>
     */
    private function averages(AcademicYear $year, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        return DB::table('examination_results')
            ->join('result_publications', 'result_publications.id', '=', 'examination_results.result_publication_id')
            ->join('examinations', 'examinations.id', '=', 'examination_results.examination_id')
            ->where('examination_results.school_id', $this->context->idOrFail())
            ->where('examinations.academic_year_id', $year->getKey())
            ->whereNull('result_publications.withdrawn_at')
            ->whereNotNull('examination_results.score')
            ->whereIn('examination_results.student_id', $studentIds)
            ->groupBy('examination_results.student_id')
            ->pluck(DB::raw('ROUND(AVG(examination_results.score), 2)'), 'examination_results.student_id')
            ->map(fn ($avg) => number_format((float) $avg, 2, '.', ''))
            ->all();
    }
}
