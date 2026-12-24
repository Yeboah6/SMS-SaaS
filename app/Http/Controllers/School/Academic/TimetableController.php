<?php

namespace App\Http\Controllers\School\Academic;

use App\Enums\People\RecordStatus;
use App\Enums\People\StaffCategory;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsAcademics;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\TimetableEntry;
use App\Models\Academic\TimetablePeriod;
use App\Models\Academic\TimetableRoom;
use App\Models\People\StaffMember;
use App\Services\Academic\TeacherScope;
use App\Services\Academic\TimetableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Class, teacher and room timetables per term; periods (with breaks) and rooms; lessons with conflict checks shown
 * before saving and enforced again by the service and the database's slot constraints.
 */
class TimetableController extends Controller
{
    use PresentsAcademics;

    public function __construct(private readonly TimetableService $timetable) {}

    public function index(Request $request): Response
    {
        return Inertia::render('school/timetable/index', $this->gridProps($request) + [
            'options' => $request->user()->hasPermissionTo(Permission::TimetableManage->value) ? [
                'classSubjects' => $this->classSubjects(),
                'rooms' => $this->roomOptions(),
            ] : null,
            'can' => ['manage' => $request->user()->hasPermissionTo(Permission::TimetableManage->value)],
        ]);
    }

    public function print(Request $request): Response
    {
        return Inertia::render('school/timetable/print', $this->gridProps($request));
    }

    public function setup(): Response
    {
        $lessons = TimetableEntry::query()->groupBy('timetable_period_id')->pluck(DB::raw('COUNT(*)'), 'timetable_period_id');
        $roomLessons = TimetableEntry::query()->whereNotNull('timetable_room_id')->groupBy('timetable_room_id')->pluck(DB::raw('COUNT(*)'), 'timetable_room_id');

        return Inertia::render('school/timetable/setup', [
            'periods' => TimetablePeriod::query()->orderBy('sort_order')->get()->map(fn (TimetablePeriod $p) => [
                'id' => $p->getKey(),
                'name' => $p->name,
                'startsAt' => $p->startTime(),
                'endsAt' => $p->endTime(),
                'isBreak' => (bool) $p->is_break,
                'lessons' => (int) ($lessons[$p->getKey()] ?? 0),
            ])->values()->all(),
            'rooms' => TimetableRoom::query()->orderBy('name')->get()->map(fn (TimetableRoom $r) => [
                'id' => $r->getKey(),
                'name' => $r->name,
                'code' => $r->code,
                'capacity' => $r->capacity,
                'status' => $r->status->value,
                'lessons' => (int) ($roomLessons[$r->getKey()] ?? 0),
            ])->values()->all(),
            'years' => $this->yearOptions(),
            'currentTerm' => ($term = $this->currentTerm()) ? (string) $term->getKey() : '',
        ]);
    }

    public function storePeriod(Request $request): RedirectResponse
    {
        $period = $this->timetable->savePeriod($request->user(), null, $request->validate(TimetableService::periodRules()));

        return back()->with('success', "{$period->name} added.");
    }

    public function updatePeriod(Request $request, TimetablePeriod $period): RedirectResponse
    {
        $this->timetable->savePeriod($request->user(), $period, $request->validate(TimetableService::periodRules()));

        return back()->with('success', 'Period saved.');
    }

    public function destroyPeriod(Request $request, TimetablePeriod $period): RedirectResponse
    {
        $this->timetable->deletePeriod($request->user(), $period);

        return back()->with('success', "{$period->name} removed.");
    }

    public function storeRoom(Request $request): RedirectResponse
    {
        $room = $this->timetable->saveRoom($request->user(), null, $request->validate(TimetableService::roomRules()));

        return back()->with('success', "{$room->name} added.");
    }

    public function updateRoom(Request $request, TimetableRoom $room): RedirectResponse
    {
        $this->timetable->saveRoom($request->user(), $room, $request->validate(TimetableService::roomRules()));

        return back()->with('success', 'Room saved.');
    }

    public function destroyRoom(Request $request, TimetableRoom $room): RedirectResponse
    {
        $this->timetable->deleteRoom($request->user(), $room);

        return back()->with('success', "{$room->name} removed.");
    }

    /** Conflicts and warnings for a lesson before it is saved (the form calls this as the user picks values). */
    public function check(Request $request): JsonResponse
    {
        $data = $request->validate(TimetableService::entryRules() + ['ignore' => ['nullable', 'integer']]);
        $ignore = empty($data['ignore']) ? null : TimetableEntry::query()->find($data['ignore']);

        return response()->json($this->timetable->check($data, $ignore));
    }

    public function storeLesson(Request $request): RedirectResponse
    {
        $this->timetable->saveEntry($request->user(), null, $request->validate(TimetableService::entryRules()));

        return back()->with('success', 'Lesson added.');
    }

    public function updateLesson(Request $request, TimetableEntry $lesson): RedirectResponse
    {
        $this->timetable->saveEntry($request->user(), $lesson, $request->validate(TimetableService::entryRules()));

        return back()->with('success', 'Lesson saved.');
    }

    public function destroyLesson(Request $request, TimetableEntry $lesson): RedirectResponse
    {
        $this->timetable->deleteEntry($request->user(), $lesson);

        return back()->with('success', 'Lesson removed.');
    }

    public function copy(Request $request): RedirectResponse
    {
        $data = $request->validate(['from_term_id' => ['required', 'integer'], 'to_term_id' => ['required', 'integer']]);
        $result = $this->timetable->copyTerm($request->user(), AcademicTerm::query()->findOrFail($data['from_term_id']), AcademicTerm::query()->findOrFail($data['to_term_id']));

        return back()->with('success', "{$result['copied']} ".str('lesson')->plural($result['copied']).' copied'.($result['skipped'] > 0 ? ", {$result['skipped']} skipped (no longer valid)." : '.'));
    }

    /**
     * The grid for the chosen term and view. A teacher opening the page without a choice sees their own timetable.
     *
     * @return array<string, mixed>
     */
    private function gridProps(Request $request): array
    {
        $data = $request->validate([
            'term' => ['nullable', 'integer'],
            'view' => ['nullable', 'in:class,teacher,room'],
            'class' => ['nullable', 'integer'],
            'stream' => ['nullable', 'integer'],
            'teacher' => ['nullable', 'integer'],
            'room' => ['nullable', 'integer'],
        ]);
        $term = empty($data['term']) ? $this->currentTerm() : AcademicTerm::query()->findOrFail($data['term']);
        $view = $data['view'] ?? null;
        $ownStaff = TeacherScope::for($request->user())->staff();

        if ($view === null && $ownStaff !== null && $ownStaff->category === StaffCategory::Teaching && empty($data['class'])) {
            $view = 'teacher';
            $data['teacher'] = $ownStaff->getKey();
        }

        $view ??= 'class';
        $filter = match ($view) {
            'teacher' => ['teacher' => $data['teacher'] ?? null],
            'room' => ['room' => $data['room'] ?? null],
            default => ['class' => $data['class'] ?? null, 'stream' => $data['stream'] ?? null],
        };
        $selected = array_filter($filter);
        $grid = $term !== null && $selected !== [] ? $this->timetable->grid($term, $filter) : null;
        $title = $this->title($view, $filter);

        return [
            'term' => $term ? $this->termOption($term) + ['year' => $term->academicYear()->value('name')] : null,
            'view' => $view,
            'filters' => [
                'term' => $term ? (string) $term->getKey() : '',
                'class' => (string) ($data['class'] ?? ''),
                'stream' => (string) ($data['stream'] ?? ''),
                'teacher' => (string) ($data['teacher'] ?? ''),
                'room' => (string) ($data['room'] ?? ''),
            ],
            'title' => $title,
            'grid' => $grid === null ? null : [
                'days' => $grid['days'],
                'periods' => $grid['periods']->map(fn (TimetablePeriod $p) => [
                    'id' => (string) $p->getKey(),
                    'name' => $p->name,
                    'startsAt' => $p->startTime(),
                    'endsAt' => $p->endTime(),
                    'isBreak' => (bool) $p->is_break,
                ])->values()->all(),
                'lessons' => $grid['lessons']->map(fn (TimetableEntry $l) => [
                    'id' => $l->getKey(),
                    'day' => (int) $l->weekday,
                    'periodId' => (string) $l->timetable_period_id,
                    'class' => trim($l->schoolClass?->name.' '.($l->stream?->name ?? '')),
                    'subject' => $l->subject?->name,
                    'subjectCode' => $l->subject?->code,
                    'teacher' => $l->teacher?->full_name,
                    'room' => $l->room?->name,
                    'notes' => $l->notes,
                    'form' => [
                        'school_class_id' => (string) $l->school_class_id,
                        'class_stream_id' => $l->class_stream_id ? (string) $l->class_stream_id : '',
                        'subject_id' => (string) $l->subject_id,
                        'staff_member_id' => $l->staff_member_id ? (string) $l->staff_member_id : '',
                        'timetable_room_id' => $l->timetable_room_id ? (string) $l->timetable_room_id : '',
                        'notes' => $l->notes ?? '',
                    ],
                ])->values()->all(),
            ],
            'years' => $this->yearOptions(),
            'classes' => $this->classOptions(),
            'teachers' => $this->teacherOptions(),
            'roomsList' => $this->roomOptions(),
            'hasPeriods' => TimetablePeriod::query()->exists(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filter
     */
    private function title(string $view, array $filter): ?string
    {
        return match ($view) {
            'teacher' => empty($filter['teacher']) ? null : StaffMember::query()->find($filter['teacher'], ['id', 'first_name', 'middle_name', 'last_name'])?->full_name,
            'room' => empty($filter['room']) ? null : TimetableRoom::query()->whereKey($filter['room'])->value('name'),
            default => empty($filter['class']) ? null : collect($this->classOptions())->firstWhere('value', (string) $filter['class'])['label'] ?? null,
        };
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function roomOptions(): array
    {
        return TimetableRoom::query()->where('status', RecordStatus::Active->value)->orderBy('name')->get(['id', 'name'])
            ->map(fn (TimetableRoom $r) => ['value' => (string) $r->getKey(), 'label' => $r->name])->values()->all();
    }
}
