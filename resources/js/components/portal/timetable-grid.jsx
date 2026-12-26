import { useState } from 'react';

import { EmptyState } from '@/components/shared/empty-state';
import { Segmented } from '@/components/shared/segmented';

/** One lesson cell: subject, and the class or teacher and room as available. */
function Lesson({ lesson }) {
    return (
        <div className="rounded-lg bg-accent/60 px-2 py-1.5 text-xs">
            <p className="font-semibold text-foreground">{lesson.subject ?? 'Lesson'}</p>
            {(lesson.class || lesson.teacher) && <p className="text-muted-foreground">{lesson.class ?? lesson.teacher}</p>}
            {lesson.room && <p className="text-muted-foreground">{lesson.room}</p>}
        </div>
    );
}

/**
 * A term timetable as a weekly grid (days across, periods down) or one day at a time. `today` (1 = Monday) opens the day
 * view on the current day.
 */
export function TimetableGrid({ timetable, today }) {
    const [view, setView] = useState('Week');
    const [day, setDay] = useState(today && timetable?.days.some((d) => d.day === today) ? today : (timetable?.days[0]?.day ?? 1));

    if (!timetable || timetable.lessons.length === 0) {
        return (
            <EmptyState
                title="No timetable yet"
                description="Lessons appear here when the school publishes the timetable for the current term."
            />
        );
    }

    const at = (d, period) => timetable.lessons.filter((l) => l.day === d && l.period === period);

    return (
        <div>
            <div className="mb-4 flex flex-wrap items-center gap-2">
                <Segmented label="View" options={['Week', 'Day']} value={view} onChange={setView} />
                {view === 'Day' && (
                    <Segmented
                        label="Day"
                        options={timetable.days.map((d) => d.name.slice(0, 3))}
                        value={timetable.days.find((d) => d.day === day)?.name.slice(0, 3)}
                        onChange={(name) => setDay(timetable.days.find((d) => d.name.slice(0, 3) === name)?.day ?? day)}
                    />
                )}
                {timetable.term && <span className="ml-auto text-xs text-muted-foreground">{timetable.term}</span>}
            </div>
            {view === 'Week' ? (
                <div className="table-wrap">
                    <table className="data-table min-w-[640px]">
                        <thead>
                            <tr>
                                <th className="w-28">Period</th>
                                {timetable.days.map((d) => (
                                    <th key={d.day} className={d.day === today ? 'text-primary' : ''}>
                                        {d.name}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {timetable.periods.map((p) => (
                                <tr key={p.id} className={p.isBreak ? 'bg-muted/40' : ''}>
                                    <td className="text-xs">
                                        <p className="font-medium">{p.name}</p>
                                        <p className="text-muted-foreground">
                                            {p.startsAt}–{p.endsAt}
                                        </p>
                                    </td>
                                    {timetable.days.map((d) => (
                                        <td key={d.day} className="align-top">
                                            <div className="grid gap-1">
                                                {at(d.day, p.id).map((l) => (
                                                    <Lesson key={l.id} lesson={l} />
                                                ))}
                                            </div>
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <ul className="divide-y rounded-xl border">
                    {timetable.periods.map((p) => {
                        const lessons = at(day, p.id);

                        return (
                            <li key={p.id} className={`flex gap-4 p-3 ${p.isBreak ? 'bg-muted/40' : ''}`}>
                                <div className="w-28 shrink-0 text-xs">
                                    <p className="font-medium">{p.name}</p>
                                    <p className="text-muted-foreground">
                                        {p.startsAt}–{p.endsAt}
                                    </p>
                                </div>
                                <div className="grid flex-1 gap-1">
                                    {lessons.length === 0 ? (
                                        <span className="text-xs text-muted-foreground">{p.isBreak ? 'Break' : 'Free'}</span>
                                    ) : (
                                        lessons.map((l) => <Lesson key={l.id} lesson={l} />)
                                    )}
                                </div>
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}
