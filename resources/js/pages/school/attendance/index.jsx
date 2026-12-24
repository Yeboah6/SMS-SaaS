import { Head, Link, router } from '@inertiajs/react';
import { ClipboardCheck } from 'lucide-react';
import { useState } from 'react';

import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { ProgressBar } from '@/components/shared/progress-bar';
import { Button } from '@/components/ui/button';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

export default function AttendanceIndex({ sessions, filters, classes, today, trackingEnabled }) {
    const f = useFilters('/school/attendance', filters);
    const [take, setTake] = useState({ class: classes[0]?.value ?? '', stream: '', date: today });
    const streams = classes.find((c) => c.value === take.class)?.streams ?? [];

    const open = (e) => {
        e.preventDefault();
        router.get('/school/attendance/register', Object.fromEntries(Object.entries(take).filter(([, v]) => v !== '')));
    };

    return (
        <>
            <Head title="Class registers" />
            <PageHeader
                title="Class registers"
                description="Daily attendance by class or stream. Each class has one register per school day; changes after it is taken are corrections with a reason."
                breadcrumbs={[{ title: 'Attendance' }, { title: 'Class registers' }]}
            />
            {!trackingEnabled && (
                <div className="panel mb-4 text-sm text-muted-foreground">
                    Attendance tracking is turned off in Settings → Attendance, so registers cannot be taken.
                </div>
            )}
            <Can permission="attendance.view">
                <form onSubmit={open} className="panel mb-5 flex flex-wrap items-end gap-3">
                    <div className="space-y-1">
                        <label htmlFor="take-class" className="text-xs font-medium">
                            Class
                        </label>
                        <select
                            id="take-class"
                            className="field"
                            value={take.class}
                            onChange={(e) => setTake({ ...take, class: e.target.value, stream: '' })}
                        >
                            {classes.length === 0 && <option value="">No classes</option>}
                            {classes.map((c) => (
                                <option key={c.value} value={c.value}>
                                    {c.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    {streams.length > 0 && (
                        <div className="space-y-1">
                            <label htmlFor="take-stream" className="text-xs font-medium">
                                Stream
                            </label>
                            <select
                                id="take-stream"
                                className="field"
                                value={take.stream}
                                onChange={(e) => setTake({ ...take, stream: e.target.value })}
                            >
                                <option value="">Whole class</option>
                                {streams.map((s) => (
                                    <option key={s.value} value={s.value}>
                                        {s.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}
                    <div className="space-y-1">
                        <label htmlFor="take-date" className="text-xs font-medium">
                            Date
                        </label>
                        <input
                            id="take-date"
                            type="date"
                            className="field"
                            max={today}
                            value={take.date}
                            onChange={(e) => setTake({ ...take, date: e.target.value })}
                        />
                    </div>
                    <Button type="submit" disabled={!take.class || !take.date}>
                        <ClipboardCheck className="size-4" /> Open register
                    </Button>
                </form>
            </Can>
            <section className="panel !p-0">
                <div className="flex flex-wrap items-center gap-2 border-b p-4">
                    <FilterSelect label="All classes" value={f.values.class} options={classes} onChange={f.set('class')} />
                    <input
                        type="date"
                        aria-label="From"
                        className="field !w-auto"
                        value={f.values.from}
                        onChange={(e) => f.set('from')(e.target.value)}
                    />
                    <input
                        type="date"
                        aria-label="To"
                        className="field !w-auto"
                        value={f.values.to}
                        onChange={(e) => f.set('to')(e.target.value)}
                    />
                </div>
                {sessions.data.length === 0 ? (
                    <EmptyState title="No registers yet" description="Registers you take appear here." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Class</th>
                                    <th>Attended</th>
                                    <th className="w-48">Rate</th>
                                    <th>Taken by</th>
                                </tr>
                            </thead>
                            <tbody>
                                {sessions.data.map((s) => {
                                    const rate = s.students > 0 ? (s.attended * 100) / s.students : 0;

                                    return (
                                        <tr key={s.id}>
                                            <td className="whitespace-nowrap">
                                                <Link href={`/school/attendance/${s.id}`} className="font-medium hover:text-primary">
                                                    {formatDate(s.date)}
                                                </Link>
                                            </td>
                                            <td>{s.class}</td>
                                            <td>
                                                {s.attended} / {s.students}
                                            </td>
                                            <td>
                                                <div className="flex items-center gap-2">
                                                    <ProgressBar value={rate} warning={rate < 80} label="Attendance rate" />
                                                    <span className="w-12 text-right text-xs">{Math.round(rate)}%</span>
                                                </div>
                                            </td>
                                            <td>{s.takenBy ?? '—'}</td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination meta={sessions.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
