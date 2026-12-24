<?php

namespace App\Services\Examinations;

use App\Enums\Academic\PaperMarksStatus;
use App\Enums\People\EmploymentStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Academic\TeachingAssignment;
use App\Models\Examinations\AssessmentMark;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationPaper;
use App\Models\People\StaffMember;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The schedule of an examination: one paper per class (or stream) and subject, with an optional date, time, venue and
 * the teacher who enters its marks. Prevents a subject being scheduled twice for the same students and a class (or
 * stream) sitting two papers at overlapping times. Each change locks the examination row.
 */
class ExaminationScheduleService
{
    use AuthorizesActions;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'school_class_id' => ['required', 'integer'],
            'class_stream_id' => ['nullable', 'integer'],
            'subject_id' => ['required', 'integer'],
            'paper_date' => ['nullable', 'date_format:Y-m-d'],
            'starts_at' => ['nullable', 'date_format:H:i', 'required_with:ends_at'],
            'ends_at' => ['nullable', 'date_format:H:i', 'required_with:starts_at', 'after:starts_at'],
            'venue' => ['nullable', 'string', 'max:60'],
            'marks_teacher_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     */
    public function add(User $actor, Examination $examination, array $data): ExaminationPaper
    {
        $this->authorize($actor, Permission::ExaminationsManage, 'You do not have permission to manage examinations.');
        $this->context->schoolOrFail();

        $paper = DB::transaction(function () use ($examination, $data) {
            $locked = $this->lockExamination($examination);
            $resolved = $this->resolve($locked, $data);
            $this->assertNoConflict($locked, $resolved, null);

            $paper = (new ExaminationPaper)->forceFill([
                'examination_id' => $locked->getKey(),
                'marks_status' => PaperMarksStatus::Pending->value,
            ] + $this->attributes($resolved));
            $this->save($paper);

            return $paper;
        });

        $this->audit->record('examinations.paper_added', $examination, $this->describe($paper), actor: $actor);

        return $paper;
    }

    /**
     * Adds a paper for every subject of the class that is not scheduled yet. The marks teacher is the class's teacher
     * of that subject when exactly one teacher teaches it.
     *
     * @return int papers added
     */
    public function generate(User $actor, Examination $examination, SchoolClass $class, ?ClassStream $stream = null): int
    {
        $this->authorize($actor, Permission::ExaminationsManage, 'You do not have permission to manage examinations.');

        $added = DB::transaction(function () use ($examination, $class, $stream) {
            $locked = $this->lockExamination($examination);
            $this->assertPlacement($class, $stream);

            $subjects = Subject::query()->where('status', RecordStatus::Active->value)
                ->whereIn('id', DB::table('class_subject')->where('school_id', $this->context->idOrFail())->where('school_class_id', $class->getKey())->select('subject_id'))
                ->orderBy('name')->get();
            $existing = ExaminationPaper::query()->where('examination_id', $locked->getKey())->where('school_class_id', $class->getKey())->get();
            $teachers = TeachingAssignment::query()->open()->where('school_class_id', $class->getKey())->whereNotNull('subject_id')
                ->when($stream !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('class_stream_id')->orWhere('class_stream_id', $stream->getKey())))
                ->get(['staff_member_id', 'subject_id'])->groupBy('subject_id');

            $added = 0;

            foreach ($subjects as $subject) {
                $covered = $existing->contains(fn (ExaminationPaper $p) => (int) $p->subject_id === (int) $subject->getKey()
                    && ($p->class_stream_id === null || $stream === null || (int) $p->class_stream_id === (int) $stream->getKey()));

                if ($covered) {
                    continue;
                }

                $candidates = ($teachers[$subject->getKey()] ?? collect())->pluck('staff_member_id')->unique();

                $this->save((new ExaminationPaper)->forceFill([
                    'examination_id' => $locked->getKey(),
                    'school_class_id' => $class->getKey(),
                    'class_stream_id' => $stream?->getKey(),
                    'subject_id' => $subject->getKey(),
                    'marks_teacher_id' => $candidates->count() === 1 ? $candidates->first() : null,
                    'marks_status' => PaperMarksStatus::Pending->value,
                ]));
                $added++;
            }

            return $added;
        });

        $this->audit->record('examinations.papers_generated', $examination, ['class' => $class->name, 'stream' => $stream?->name, 'added' => $added], actor: $actor);

        return $added;
    }

    /**
     * The class, stream and subject of a paper can change only while it has no marks.
     *
     * @param  array<string, mixed>  $data  validated with rules()
     */
    public function update(User $actor, ExaminationPaper $paper, array $data): ExaminationPaper
    {
        $this->authorize($actor, Permission::ExaminationsManage, 'You do not have permission to manage examinations.');

        DB::transaction(function () use ($paper, $data) {
            $examination = $this->lockExamination($paper->loadMissing('examination')->examination);
            $current = ExaminationPaper::query()->whereKey($paper->getKey())->lockForUpdate()->firstOrFail();
            $resolved = $this->resolve($examination, $data, $current);

            $moved = (int) $resolved['class']->getKey() !== (int) $current->school_class_id
                || (int) ($resolved['stream']?->getKey() ?? 0) !== (int) ($current->class_stream_id ?? 0)
                || (int) $resolved['subject']->getKey() !== (int) $current->subject_id;

            if ($moved && AssessmentMark::query()->where('examination_paper_id', $current->getKey())->exists()) {
                throw ValidationException::withMessages(['school_class_id' => 'Marks have been entered for this paper, so its class and subject cannot change.']);
            }

            $this->assertNoConflict($examination, $resolved, $current);
            $current->forceFill($this->attributes($resolved));
            $this->save($current);
        });

        $paper->refresh();
        $this->audit->record('examinations.paper_updated', $paper->loadMissing('examination')->examination, $this->describe($paper), actor: $actor);

        return $paper;
    }

    public function remove(User $actor, ExaminationPaper $paper): void
    {
        $this->authorize($actor, Permission::ExaminationsManage, 'You do not have permission to manage examinations.');
        $described = $this->describe($paper);

        DB::transaction(function () use ($paper) {
            $this->lockExamination($paper->loadMissing('examination')->examination);

            if (AssessmentMark::query()->where('examination_paper_id', $paper->getKey())->exists()) {
                throw ValidationException::withMessages(['paper' => 'Marks have been entered for this paper, so it cannot be removed.']);
            }

            $paper->delete();
        });

        $this->audit->record('examinations.paper_removed', $paper->loadMissing('examination')->examination, $described, actor: $actor);
    }

    private function lockExamination(Examination $examination): Examination
    {
        $locked = Examination::query()->whereKey($examination->getKey())->lockForUpdate()->firstOrFail();

        if ($locked->isPublished()) {
            throw ValidationException::withMessages(['examination' => 'Results of this examination are published. Withdraw them before changing the schedule.']);
        }

        return $locked;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{class: SchoolClass, stream: ClassStream|null, subject: Subject, date: string|null, starts: string|null, ends: string|null, venue: string|null, teacher: StaffMember|null}
     */
    private function resolve(Examination $examination, array $data, ?ExaminationPaper $current = null): array
    {
        $class = SchoolClass::query()->find($data['school_class_id']);

        if ($class === null) {
            throw ValidationException::withMessages(['school_class_id' => 'Choose a class of this school.']);
        }

        $stream = empty($data['class_stream_id']) ? null : ClassStream::query()->find($data['class_stream_id']);

        if (! empty($data['class_stream_id']) && $stream === null) {
            throw ValidationException::withMessages(['class_stream_id' => "Choose a stream of {$class->name}."]);
        }

        $this->assertPlacement($class, $stream, $current);

        $subject = Subject::query()->find($data['subject_id']);

        if ($subject === null || ($subject->status !== RecordStatus::Active && (int) $current?->subject_id !== (int) $subject->getKey())) {
            throw ValidationException::withMessages(['subject_id' => 'Choose an active subject.']);
        }

        if (! DB::table('class_subject')->where('school_id', $this->context->idOrFail())->where('school_class_id', $class->getKey())->where('subject_id', $subject->getKey())->exists()) {
            throw ValidationException::withMessages(['subject_id' => "{$subject->name} is not taught in {$class->name}."]);
        }

        $date = $data['paper_date'] ?? null;

        if ($date !== null) {
            $day = CarbonImmutable::parse($date);

            if ($day->lt($examination->starts_on) || $day->gt($examination->ends_on)) {
                throw ValidationException::withMessages(['paper_date' => "Choose a date within the examination ({$examination->starts_on->format('j M')} to {$examination->ends_on->format('j M Y')})."]);
            }
        }

        $starts = $data['starts_at'] ?? null;
        $ends = $data['ends_at'] ?? null;

        if ($starts !== null && $date === null) {
            throw ValidationException::withMessages(['paper_date' => 'Choose a date for a timed paper.']);
        }

        $teacher = null;

        if (! empty($data['marks_teacher_id'])) {
            $teacher = StaffMember::query()->find($data['marks_teacher_id']);
            $unchanged = $teacher !== null && (int) $current?->marks_teacher_id === (int) $teacher->getKey();

            if ($teacher === null || ! $teacher->isTeacher() || ($teacher->employment_status !== EmploymentStatus::Active && ! $unchanged)) {
                throw ValidationException::withMessages(['marks_teacher_id' => 'Choose an active teacher of this school.']);
            }
        }

        return [
            'class' => $class, 'stream' => $stream, 'subject' => $subject, 'date' => $date, 'starts' => $starts, 'ends' => $ends,
            'venue' => isset($data['venue']) && trim((string) $data['venue']) !== '' ? trim((string) $data['venue']) : null, 'teacher' => $teacher,
        ];
    }

    private function assertPlacement(SchoolClass $class, ?ClassStream $stream, ?ExaminationPaper $current = null): void
    {
        if ($class->status !== RecordStatus::Active && (int) $current?->school_class_id !== (int) $class->getKey()) {
            throw ValidationException::withMessages(['school_class_id' => "{$class->name} is inactive."]);
        }

        if ($stream !== null && (int) $stream->school_class_id !== (int) $class->getKey()) {
            throw ValidationException::withMessages(['class_stream_id' => "Choose a stream of {$class->name}."]);
        }
    }

    /**
     * @param  array{class: SchoolClass, stream: ClassStream|null, subject: Subject, date: string|null, starts: string|null, ends: string|null}  $p
     */
    private function assertNoConflict(Examination $examination, array $p, ?ExaminationPaper $ignore): void
    {
        $streamId = $p['stream']?->getKey();
        $overlapping = ExaminationPaper::query()->where('examination_id', $examination->getKey())
            ->where('school_class_id', $p['class']->getKey())
            ->when($ignore !== null, fn ($q) => $q->whereKeyNot($ignore->getKey()))
            // Papers for the same students: a whole-class paper overlaps every stream paper of the class.
            ->when($streamId !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('class_stream_id')->orWhere('class_stream_id', $streamId)))
            ->with(['subject:id,name', 'stream:id,name', 'schoolClass:id,name'])
            ->get();

        $duplicate = $overlapping->first(fn (ExaminationPaper $paper) => (int) $paper->subject_id === (int) $p['subject']->getKey());

        if ($duplicate !== null) {
            throw ValidationException::withMessages(['subject_id' => "{$p['subject']->name} is already scheduled for ".trim($p['class']->name.' '.($duplicate->stream?->name ?? '')).' in this examination.']);
        }

        if ($p['date'] === null || $p['starts'] === null) {
            return;
        }

        $clash = $overlapping->first(fn (ExaminationPaper $paper) => $paper->paper_date?->toDateString() === $p['date']
            && $paper->starts_at !== null && $paper->startTime() < $p['ends'] && $p['starts'] < $paper->endTime());

        if ($clash !== null) {
            throw ValidationException::withMessages(['starts_at' => trim($p['class']->name.' '.($clash->stream?->name ?? ''))." already sits {$clash->subject->name} from {$clash->startTime()} to {$clash->endTime()} on ".CarbonImmutable::parse($p['date'])->format('D j M').'. Choose another time.']);
        }
    }

    /**
     * @param  array{class: SchoolClass, stream: ClassStream|null, subject: Subject, date: string|null, starts: string|null, ends: string|null, venue: string|null, teacher: StaffMember|null}  $p
     * @return array<string, mixed>
     */
    private function attributes(array $p): array
    {
        return [
            'school_class_id' => $p['class']->getKey(),
            'class_stream_id' => $p['stream']?->getKey(),
            'subject_id' => $p['subject']->getKey(),
            'paper_date' => $p['date'],
            'starts_at' => $p['starts'],
            'ends_at' => $p['ends'],
            'venue' => $p['venue'],
            'marks_teacher_id' => $p['teacher']?->getKey(),
        ];
    }

    private function save(ExaminationPaper $paper): void
    {
        try {
            $paper->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['subject_id' => 'This subject is already scheduled for the class in this examination.']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(ExaminationPaper $paper): array
    {
        $paper->loadMissing(['schoolClass:id,name', 'stream:id,name', 'subject:id,name']);

        return ['paper' => $paper->label(), 'date' => $paper->paper_date?->toDateString()];
    }
}
