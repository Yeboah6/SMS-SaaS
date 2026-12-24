<?php

namespace App\Http\Controllers\School\Academic;

use App\Enums\Academic\CalendarEventType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Academic\CalendarEvent;
use App\Services\Academic\CalendarEventService;
use App\Services\Academic\CalendarFeed;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The school calendar: academic years and terms, published examinations, and the school's own events. */
class CalendarController extends Controller
{
    public function __construct(private readonly CalendarEventService $events) {}

    public function index(Request $request, CalendarFeed $feed): Response
    {
        $filters = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = CarbonImmutable::parse(($filters['month'] ?? CarbonImmutable::today()->format('Y-m')).'-01');
        $from = $month->startOfMonth();
        $to = $month->endOfMonth();
        $draftExams = $request->user()->hasPermissionTo(Permission::ExaminationsManage->value);

        return Inertia::render('school/calendar/index', [
            'month' => $month->format('Y-m'),
            'monthLabel' => $month->format('F Y'),
            'previous' => $month->subMonth()->format('Y-m'),
            'next' => $month->addMonth()->format('Y-m'),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'items' => $feed->between($from, $to, $draftExams),
            'upcoming' => $feed->upcoming(60, 10),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('school/calendar/create', ['types' => $this->types()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $event = $this->events->create($request->user(), $request->validate(CalendarEventService::rules()));

        return redirect('/school/calendar?month='.$event->starts_on->format('Y-m'))->with('success', "{$event->title} added to the calendar.");
    }

    public function show(CalendarEvent $event): Response
    {
        $event->load(['academicYear:id,name', 'creator:id,name']);

        return Inertia::render('school/calendar/show', ['event' => $this->present($event)]);
    }

    public function edit(CalendarEvent $event): Response
    {
        return Inertia::render('school/calendar/edit', ['event' => $this->present($event), 'types' => $this->types()]);
    }

    public function update(Request $request, CalendarEvent $event): RedirectResponse
    {
        $this->events->update($request->user(), $event, $request->validate(CalendarEventService::rules()));

        return redirect("/school/calendar/{$event->public_id}")->with('success', 'Event saved.');
    }

    public function destroy(Request $request, CalendarEvent $event): RedirectResponse
    {
        $this->events->delete($request->user(), $event);

        return redirect('/school/calendar?month='.$event->starts_on->format('Y-m'))->with('success', "{$event->title} removed from the calendar.");
    }

    /**
     * @return array<string, mixed>
     */
    private function present(CalendarEvent $event): array
    {
        return [
            'id' => $event->public_id,
            'title' => $event->title,
            'eventType' => $event->event_type->value,
            'eventTypeLabel' => $event->event_type->label(),
            'startsOn' => $event->starts_on->toDateString(),
            'endsOn' => $event->ends_on->toDateString(),
            'isSchoolClosed' => $event->is_school_closed,
            'description' => $event->description,
            'academicYear' => $event->relationLoaded('academicYear') ? $event->academicYear?->name : null,
            'createdBy' => $event->relationLoaded('creator') ? $event->creator?->name : null,
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function types(): array
    {
        return array_map(fn (CalendarEventType $t) => ['value' => $t->value, 'label' => $t->label()], CalendarEventType::cases());
    }
}
