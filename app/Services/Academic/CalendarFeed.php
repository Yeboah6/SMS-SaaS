<?php

namespace App\Services\Academic;

use App\Enums\Academic\ExaminationStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\CalendarEvent;
use App\Models\Examinations\Examination;
use Carbon\CarbonImmutable;

/**
 * The school's calendar as one dated list: academic years and terms (from Settings → Academic years), examinations
 * (from the examination module) and the school's own events. Nothing is copied: each item is read from its source.
 */
class CalendarFeed
{
    /**
     * Items touching the inclusive range, sorted by start date.
     *
     * @return array<int, array<string, mixed>>
     */
    public function between(CarbonImmutable $from, CarbonImmutable $to, bool $includeDraftExaminations = false): array
    {
        $a = $from->toDateString();
        $b = $to->toDateString();
        $items = [];

        foreach (AcademicYear::query()->where('start_date', '<=', $b)->where('end_date', '>=', $a)->get() as $year) {
            $items[] = $this->item('year', "Academic year {$year->name}", $year->start_date, $year->end_date, ['status' => $year->status->value]);
        }

        foreach (AcademicTerm::query()->with('academicYear:id,name')->where('start_date', '<=', $b)->where('end_date', '>=', $a)->get() as $term) {
            $items[] = $this->item('term', "{$term->name} ({$term->academicYear?->name})", $term->start_date, $term->end_date, ['status' => $term->status->value]);
        }

        $examinations = Examination::query()->with('term:id,name')->where('starts_on', '<=', $b)->where('ends_on', '>=', $a)
            ->when(! $includeDraftExaminations, fn ($q) => $q->where('status', '!=', ExaminationStatus::Draft->value))->get();

        foreach ($examinations as $exam) {
            $items[] = $this->item('examination', $exam->name, $exam->starts_on, $exam->ends_on, [
                'status' => $exam->status->value,
                'href' => '/school/examinations/'.$exam->public_id,
                'detail' => $exam->term?->name,
            ]);
        }

        foreach (CalendarEvent::query()->overlapping($a, $b)->get() as $event) {
            $items[] = $this->item('event', $event->title, $event->starts_on, $event->ends_on, [
                'id' => $event->public_id,
                'eventType' => $event->event_type->value,
                'eventTypeLabel' => $event->event_type->label(),
                'closed' => $event->is_school_closed,
                'description' => $event->description,
                'href' => '/school/calendar/'.$event->public_id,
            ]);
        }

        usort($items, fn ($x, $y) => [$x['startsOn'], $x['order']] <=> [$y['startsOn'], $y['order']]);

        return $items;
    }

    /**
     * Upcoming dates for the dashboard: events and examinations starting in the next $days days, and term or year
     * starts and ends in that window.
     *
     * @return array<int, array<string, mixed>>
     */
    public function upcoming(int $days = 30, int $limit = 8): array
    {
        $today = CarbonImmutable::today();
        $until = $today->addDays($days);
        $items = [];

        foreach ($this->between($today, $until) as $item) {
            if (in_array($item['kind'], ['year', 'term'], true)) {
                foreach (['startsOn' => 'starts', 'endsOn' => 'ends'] as $key => $verb) {
                    if ($item[$key] >= $today->toDateString() && $item[$key] <= $until->toDateString()) {
                        $items[] = ['date' => $item[$key]] + $item + ['note' => "{$item['title']} {$verb}"];
                    }
                }

                continue;
            }

            $items[] = ['date' => max($item['startsOn'], $today->toDateString())] + $item;
        }

        usort($items, fn ($x, $y) => $x['date'] <=> $y['date']);

        return array_slice($items, 0, $limit);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function item(string $kind, string $title, mixed $start, mixed $end, array $extra = []): array
    {
        return [
            'kind' => $kind,
            'title' => $title,
            'startsOn' => CarbonImmutable::parse($start)->toDateString(),
            'endsOn' => CarbonImmutable::parse($end)->toDateString(),
            'order' => ['year' => 0, 'term' => 1, 'examination' => 2, 'event' => 3][$kind],
        ] + $extra;
    }
}
