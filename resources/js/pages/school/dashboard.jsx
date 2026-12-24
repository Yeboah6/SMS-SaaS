import { Head, Link } from '@inertiajs/react';
import { CalendarDays, CheckCircle2, ChevronRight, ClipboardCheck } from 'lucide-react';

import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { ProgressBar } from '@/components/shared/progress-bar';
import { StatCard } from '@/components/shared/stat-card';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

const KIND_LABELS = { year: 'Academic year', term: 'Term', examination: 'Examination', event: 'Event' };

export default function SchoolDashboard({ setup, academic }) {
    const { year, term, attendance, upcoming, can } = academic;
    const taken = attendance && attendance.classes > 0 ? (attendance.registers * 100) / attendance.classes : 0;

    return (
        <>
            <Head title="School dashboard" />
            <PageHeader
                title="School dashboard"
                description="Today at your school."
                breadcrumbs={[{ title: 'School' }, { title: 'Dashboard' }]}
            />
            {setup?.completed && setup.reminders.length > 0 && (
                <section className="panel mb-5">
                    <div className="flex items-center gap-2">
                        <CheckCircle2 className="size-5 text-success" />
                        <h2 className="panel-title">Set-up complete</h2>
                    </div>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Some optional settings were skipped. You can configure them at any time:
                    </p>
                    <ul className="mt-3 flex flex-wrap gap-2">
                        {setup.reminders.map((reminder) => (
                            <li key={reminder.href}>
                                <Link
                                    href={reminder.href}
                                    className="inline-flex items-center gap-1 rounded-full border px-3 py-1.5 text-xs font-medium hover:bg-muted"
                                >
                                    {reminder.label} <ChevronRight className="size-3" />
                                </Link>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
            <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard
                    label="Academic year"
                    value={year?.name ?? 'None current'}
                    hint={
                        year
                            ? `${formatDate(year.startDate)} – ${formatDate(year.endDate)}`
                            : can.manageYears
                              ? 'Make a year current in Settings'
                              : undefined
                    }
                    featured
                />
                <StatCard
                    label="Term"
                    value={term?.name ?? 'None current'}
                    hint={term ? `${term.daysLeft} days to ${formatDate(term.endDate)}` : undefined}
                />
                {attendance && (
                    <>
                        <StatCard
                            label="Registers taken today"
                            value={`${attendance.registers} / ${attendance.classes}`}
                            hint={attendance.classes ? `${Math.round(taken)}% of classes` : 'No active classes'}
                        />
                        <StatCard
                            label="Present today"
                            value={attendance.present}
                            hint={`${attendance.absent} absent of ${attendance.marked} marked`}
                        />
                    </>
                )}
            </div>
            <div className="grid gap-5 xl:grid-cols-2">
                {attendance && (
                    <section className="panel">
                        <div className="flex items-center justify-between">
                            <h2 className="panel-title">Attendance today</h2>
                            {can.takeAttendance && (
                                <Button size="sm" asChild>
                                    <Link href="/school/attendance">
                                        <ClipboardCheck className="size-4" /> Take a register
                                    </Link>
                                </Button>
                            )}
                        </div>
                        <div className="mt-4">
                            <div className="mb-1 flex justify-between text-xs">
                                <span>Class registers taken</span>
                                <span>
                                    {attendance.registers} / {attendance.classes}
                                </span>
                            </div>
                            <ProgressBar value={taken} warning={taken < 100} label="Registers taken" />
                        </div>
                    </section>
                )}
                {upcoming && (
                    <section className="panel">
                        <div className="flex items-center justify-between">
                            <h2 className="panel-title">Coming up</h2>
                            <Link
                                href="/school/calendar"
                                className="inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                            >
                                <CalendarDays className="size-3.5" /> Calendar
                            </Link>
                        </div>
                        {upcoming.length === 0 ? (
                            <EmptyState title="Nothing in the next 30 days" />
                        ) : (
                            <ul className="mt-3 divide-y">
                                {upcoming.map((item) => (
                                    <li
                                        key={`${item.kind}-${item.title}-${item.date}-${item.note ?? ''}`}
                                        className="flex items-center justify-between gap-3 py-2 text-sm"
                                    >
                                        <div className="min-w-0">
                                            {item.href ? (
                                                <Link href={item.href} className="block truncate font-medium hover:text-primary">
                                                    {item.note ?? item.title}
                                                </Link>
                                            ) : (
                                                <p className="truncate font-medium">{item.note ?? item.title}</p>
                                            )}
                                            <p className="text-xs text-muted-foreground">
                                                {item.eventTypeLabel ?? KIND_LABELS[item.kind]}
                                                {item.closed ? ' · school closed' : ''}
                                            </p>
                                        </div>
                                        <span className="shrink-0 text-xs text-muted-foreground">{formatDate(item.date)}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                )}
            </div>
        </>
    );
}
