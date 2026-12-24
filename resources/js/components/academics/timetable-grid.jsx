/**
 * A week grid: periods down, school days across. `renderCell(day, period, lessons)` draws each slot; breaks span the
 * whole row. Used by the timetable page and its print view.
 */
export function TimetableGrid({ grid, renderCell, compact = false }) {
    return (
        <div className="table-wrap">
            <table className={`data-table ${compact ? 'text-xs' : ''}`}>
                <thead>
                    <tr>
                        <th className="w-32">Period</th>
                        {grid.days.map((d) => (
                            <th key={d.day}>{d.name}</th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {grid.periods.map((p) => (
                        <tr key={p.id} className={p.isBreak ? 'bg-muted/60' : ''}>
                            <td className="align-top whitespace-nowrap">
                                <span className="font-medium">{p.name}</span>
                                <span className="block text-xs text-muted-foreground">
                                    {p.startsAt}–{p.endsAt}
                                </span>
                            </td>
                            {p.isBreak ? (
                                <td
                                    colSpan={grid.days.length}
                                    className="text-center text-xs tracking-wide text-muted-foreground uppercase"
                                >
                                    {p.name}
                                </td>
                            ) : (
                                grid.days.map((d) => (
                                    <td key={d.day} className="min-w-36 align-top">
                                        {renderCell(
                                            d,
                                            p,
                                            grid.lessons.filter((l) => l.day === d.day && l.periodId === p.id),
                                        )}
                                    </td>
                                ))
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

/** One lesson as shown in a grid cell; the part that names the current view (class, teacher or room) is left out. */
export function LessonCard({ lesson, view }) {
    return (
        <div className="rounded-lg border bg-accent/40 p-1.5 text-left text-xs leading-snug">
            <p className="font-semibold">{lesson.subject}</p>
            {view !== 'class' && <p>{lesson.class}</p>}
            {view !== 'teacher' && <p className="text-muted-foreground">{lesson.teacher ?? 'No teacher'}</p>}
            {view !== 'room' && lesson.room && <p className="text-muted-foreground">{lesson.room}</p>}
        </div>
    );
}
