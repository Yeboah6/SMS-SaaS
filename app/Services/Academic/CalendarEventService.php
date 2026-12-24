<?php

namespace App\Services\Academic;

use App\Enums\Academic\CalendarEventType;
use App\Enums\Permission;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\CalendarEvent;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Holidays, school events and important dates. The school comes from the server-side context and the academic year
 * is worked out from the dates, so neither can be supplied by the browser.
 */
class CalendarEventService
{
    use AuthorizesActions;

    /** An event may last at most this many days (a long vacation fits; a typo of a year does not). */
    public const MAX_DAYS = 120;

    public function __construct(private readonly SchoolContext $context, private readonly AuditLogger $audit) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:150'],
            'event_type' => ['required', Rule::enum(CalendarEventType::class)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'is_school_closed' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     */
    public function create(User $actor, array $data): CalendarEvent
    {
        $this->authorize($actor, Permission::CalendarManage, 'You do not have permission to manage the school calendar.');
        $this->context->schoolOrFail();

        $event = DB::transaction(function () use ($actor, $data): CalendarEvent {
            $event = (new CalendarEvent)->forceFill($this->attributes($data) + ['created_by' => $actor->getKey(), 'updated_by' => $actor->getKey()]);
            $event->save();

            return $event;
        });

        $this->audit->record('calendar.event_created', $event, $this->summary($event), actor: $actor);

        return $event;
    }

    /**
     * @param  array<string, mixed>  $data  validated with rules()
     */
    public function update(User $actor, CalendarEvent $event, array $data): CalendarEvent
    {
        $this->authorize($actor, Permission::CalendarManage, 'You do not have permission to manage the school calendar.');

        $event->forceFill($this->attributes($data) + ['updated_by' => $actor->getKey()]);
        $changed = array_keys($event->getDirty());
        $event->save();

        $this->audit->record('calendar.event_updated', $event, ['fields' => $changed] + $this->summary($event), actor: $actor);

        return $event;
    }

    public function delete(User $actor, CalendarEvent $event): void
    {
        $this->authorize($actor, Permission::CalendarManage, 'You do not have permission to manage the school calendar.');

        $event->delete();
        $this->audit->record('calendar.event_deleted', $event, $this->summary($event), actor: $actor);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $start = CarbonImmutable::parse($data['starts_on']);
        $end = CarbonImmutable::parse($data['ends_on'] ?? $data['starts_on']);

        if ($end->lt($start)) {
            throw ValidationException::withMessages(['ends_on' => 'The event cannot end before it starts.']);
        }

        if ($start->diffInDays($end) + 1 > self::MAX_DAYS) {
            throw ValidationException::withMessages(['ends_on' => 'An event can last at most '.self::MAX_DAYS.' days. Check the dates.']);
        }

        $year = AcademicYear::query()->where('start_date', '<=', $start->toDateString())->where('end_date', '>=', $start->toDateString())->first();

        return [
            'title' => trim($data['title']),
            'event_type' => CalendarEventType::from($data['event_type']),
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
            'is_school_closed' => (bool) ($data['is_school_closed'] ?? false),
            'description' => $data['description'] ?? null,
            'academic_year_id' => $year?->getKey(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(CalendarEvent $event): array
    {
        return [
            'title' => $event->title,
            'type' => $event->event_type->value,
            'starts_on' => $event->starts_on->toDateString(),
            'ends_on' => $event->ends_on->toDateString(),
        ];
    }
}
