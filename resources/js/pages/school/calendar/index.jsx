import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Plus } from 'lucide-react';
import { useMemo } from 'react';

import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

const KIND_STYLES = {
    year: 'bg-muted text-muted-foreground',
    term: 'bg-accent text-primary',
    examination: 'bg-warning-soft text-foreground',
    event: 'bg-success-soft text-foreground',
};
const KIND_LABELS = { year: 'Academic year', term: 'Term', examination: 'Examination', event: 'Event' };
const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

/** ISO date (YYYY-MM-DD) for a local date, without time zone shifts. */
const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

function ItemChip({ item }) {
    const label = item.kind === 'event' && item.closed ? `${item.title} (closed)` : item.title;
    const className = `block truncate rounded px-1.5 py-0.5 text-[11px] font-medium ${KIND_STYLES[item.kind]}`;

    return item.href ? (
        <Link href={item.href} className={`${className} hover:underline`} title={label}>
            {label}
        </Link>
    ) : (
        <span className={className} title={label}>
            {label}
        </span>
    );
}

export default function Calendar({ month, monthLabel, previous, next, from, items, upcoming }) {
    const go = (m) => router.get('/school/calendar', { month: m }, { preserveScroll: true });

    // Weeks of the month grid, Monday first. Year and term spans are shown only on their first and last days.
    const weeks = useMemo(() => {
        const first = new Date(`${from}T00:00:00`);
        const start = new Date(first);
        start.setDate(first.getDate() - ((first.getDay() + 6) % 7));
        const rows = [];
        const cursor = new Date(start);

        do {
            const week = [];

            for (let i = 0; i < 7; i++) {
                const day = iso(cursor);
                week.push({
                    day,
                    inMonth: day.slice(0, 7) === month,
                    items: items.filter((item) =>
                        item.kind === 'year' || item.kind === 'term'
                            ? item.startsOn === day || item.endsOn === day
                            : item.startsOn <= day && item.endsOn >= day,
                    ),
                });
                cursor.setDate(cursor.getDate() + 1);
            }

            rows.push(week);
        } while (iso(cursor).slice(0, 7) === month);

        return rows;
    }, [from, items, month]);

    const today = iso(new Date());

    return (
        <>
            <Head title="Calendar" />
            <PageHeader
                title="Academic calendar"
                description="Academic years and terms, examinations and the school's own events in one place. Years and terms are managed in Settings; examinations in Examinations."
                breadcrumbs={[{ title: 'Academics' }, { title: 'Calendar' }]}
                actions={
                    <Can permission="calendar.manage">
                        <Button asChild>
                            <Link href="/school/calendar/create">
                                <Plus className="size-4" /> Add event
                            </Link>
                        </Button>
                    </Can>
                }
            />
            <div className="grid gap-5 xl:grid-cols-[1fr_320px]">
                <section className="panel !p-0">
                    <div className="flex items-center justify-between gap-2 border-b p-4">
                        <Button variant="ghost" size="sm" onClick={() => go(previous)} aria-label="Previous month">
                            <ChevronLeft />
                        </Button>
                        <h2 className="panel-title">{monthLabel}</h2>
                        <Button variant="ghost" size="sm" onClick={() => go(next)} aria-label="Next month">
                            <ChevronRight />
                        </Button>
                    </div>
                    <div className="hidden md:block">
                        <div className="grid grid-cols-7 border-b text-center text-xs font-medium text-muted-foreground">
                            {WEEKDAYS.map((d) => (
                                <div key={d} className="py-2">
                                    {d}
                                </div>
                            ))}
                        </div>
                        {weeks.map((week) => (
                            <div key={week[0].day} className="grid grid-cols-7 border-b last:border-b-0">
                                {week.map((cell) => (
                                    <div
                                        key={cell.day}
                                        className={`min-h-24 space-y-1 border-r p-1.5 last:border-r-0 ${cell.inMonth ? '' : 'bg-muted/40 text-muted-foreground'}`}
                                    >
                                        <div
                                            className={`text-xs ${cell.day === today ? 'inline-flex size-5 items-center justify-center rounded-full bg-primary font-semibold text-primary-foreground' : ''}`}
                                        >
                                            {Number(cell.day.slice(8))}
                                        </div>
                                        {cell.items.slice(0, 3).map((item) => (
                                            <ItemChip key={`${item.kind}-${item.title}-${item.startsOn}`} item={item} />
                                        ))}
                                        {cell.items.length > 3 && (
                                            <span className="text-[11px] text-muted-foreground">+{cell.items.length - 3} more</span>
                                        )}
                                    </div>
                                ))}
                            </div>
                        ))}
                    </div>
                    <div className="md:hidden">
                        {items.length === 0 ? (
                            <EmptyState title="Nothing this month" />
                        ) : (
                            <ul className="divide-y">
                                {items.map((item) => (
                                    <li key={`${item.kind}-${item.title}-${item.startsOn}`} className="space-y-1 p-4">
                                        <ItemChip item={item} />
                                        <p className="text-xs text-muted-foreground">
                                            {formatDate(item.startsOn)}
                                            {item.endsOn !== item.startsOn && ` – ${formatDate(item.endsOn)}`}
                                        </p>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                    <div className="flex flex-wrap gap-3 border-t p-4 text-xs text-muted-foreground">
                        {Object.entries(KIND_LABELS).map(([kind, label]) => (
                            <span key={kind} className="inline-flex items-center gap-1.5">
                                <span className={`size-2.5 rounded-sm ${KIND_STYLES[kind]}`} /> {label}
                            </span>
                        ))}
                    </div>
                </section>
                <aside className="panel">
                    <h2 className="panel-title">Coming up</h2>
                    <p className="mt-1 text-xs text-muted-foreground">The next 60 days.</p>
                    {upcoming.length === 0 ? (
                        <p className="mt-4 text-sm text-muted-foreground">Nothing scheduled.</p>
                    ) : (
                        <ul className="mt-4 space-y-3">
                            {upcoming.map((item) => (
                                <li key={`${item.kind}-${item.title}-${item.date}-${item.note ?? ''}`} className="flex gap-3">
                                    <div className="w-12 shrink-0 text-center">
                                        <div className="text-[11px] text-muted-foreground uppercase">
                                            {new Date(`${item.date}T00:00:00`).toLocaleDateString(undefined, { month: 'short' })}
                                        </div>
                                        <div className="text-lg leading-none font-semibold">{Number(item.date.slice(8))}</div>
                                    </div>
                                    <div className="min-w-0">
                                        {item.href ? (
                                            <Link href={item.href} className="block truncate text-sm font-medium hover:text-primary">
                                                {item.note ?? item.title}
                                            </Link>
                                        ) : (
                                            <p className="truncate text-sm font-medium">{item.note ?? item.title}</p>
                                        )}
                                        <p className="text-xs text-muted-foreground">
                                            {item.eventTypeLabel ?? KIND_LABELS[item.kind]}
                                            {item.closed ? ' · school closed' : ''}
                                        </p>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </aside>
            </div>
        </>
    );
}
