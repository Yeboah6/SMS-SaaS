import { Deferred, Head, Link } from '@inertiajs/react';
import { CalendarDays, CheckCircle2, ChevronRight, ClipboardCheck, Megaphone, Wallet } from 'lucide-react';

import { AnnouncementCard } from '@/components/communication/inbox';
import { EmptyState } from '@/components/shared/empty-state';
import { SkeletonCard, SkeletonCards, SkeletonPanel } from '@/components/shared/loading-skeleton';
import { PageHeader } from '@/components/shared/page-header';
import { ProgressBar } from '@/components/shared/progress-bar';
import { StatCard } from '@/components/shared/stat-card';
import { Button } from '@/components/ui/button';
import { formatDate, formatMoney, formatRelative } from '@/utils/format';

const KIND_LABELS = { year: 'Academic year', term: 'Term', examination: 'Examination', event: 'Event' };

/** People, classes and staff attendance; each card appears only when the member may see those records. */
function PeopleRow({ summary }) {
    const { students, staff, classes, staffAttendance } = summary;

    if (!students && !staff && !classes && !staffAttendance) {
        return null;
    }

    return (
        <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            {students && (
                <StatCard
                    label="Students"
                    value={students.total}
                    hint={`${students.active} active${students.applicants ? ` · ${students.applicants} applicants` : ''}`}
                />
            )}
            {staff && (
                <StatCard
                    label={staff.staff === null ? 'Teachers' : 'Staff'}
                    value={staff.staff ?? staff.teachers}
                    hint={staff.staff === null ? undefined : `${staff.teachers} teachers`}
                />
            )}
            {classes && <StatCard label="Classes" value={classes.classes} hint={`${classes.streams} streams`} />}
            {staffAttendance && (
                <StatCard
                    label="Staff present today"
                    value={staffAttendance.present}
                    hint={
                        staffAttendance.recorded
                            ? `${staffAttendance.absent} absent · ${staffAttendance.recorded} of ${staffAttendance.employed} recorded`
                            : 'Not recorded yet today'
                    }
                />
            )}
        </div>
    );
}

function FeesPanel({ fees }) {
    return (
        <section className="panel">
            <div className="flex items-center justify-between">
                <h2 className="panel-title">School fees</h2>
                <Link href="/school/finance" className="inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline">
                    <Wallet className="size-3.5" /> Finance
                </Link>
            </div>
            <dl className="mt-3 grid grid-cols-2 gap-4 text-sm">
                <div>
                    <dt className="text-xs text-muted-foreground">Outstanding</dt>
                    <dd className="text-lg font-semibold">{formatMoney(fees.outstanding, fees.currency)}</dd>
                    <dd className="text-xs text-muted-foreground">
                        {fees.openInvoices} open invoices{fees.overdueInvoices ? ` · ${fees.overdueInvoices} overdue` : ''}
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Collected this month</dt>
                    <dd className="text-lg font-semibold">{formatMoney(fees.collectedThisMonth, fees.currency)}</dd>
                    <dd className="text-xs text-muted-foreground">{formatMoney(fees.collectedToday, fees.currency)} today</dd>
                </div>
            </dl>
        </section>
    );
}

function ActivityPanel({ activity }) {
    return (
        <section className="panel">
            <h2 className="panel-title">Recent activity</h2>
            {activity.length === 0 ? (
                <EmptyState title="No activity yet" />
            ) : (
                <ul className="mt-3 divide-y">
                    {activity.map((item) => (
                        <li key={item.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                            <div className="min-w-0">
                                <p className="truncate font-medium">{item.label}</p>
                                {item.actor && <p className="text-xs text-muted-foreground">{item.actor}</p>}
                            </div>
                            <span className="shrink-0 text-xs text-muted-foreground">{formatRelative(item.at)}</span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function AnnouncementsPanel({ announcements }) {
    return (
        <section className="panel">
            <div className="flex items-center justify-between">
                <h2 className="panel-title">Announcements</h2>
                <Link
                    href="/school/announcements"
                    className="inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                >
                    <Megaphone className="size-3.5" /> All announcements
                </Link>
            </div>
            {announcements.length === 0 ? (
                <EmptyState title="No announcements" />
            ) : (
                <div className="mt-3 grid gap-3">
                    {announcements.map((item) => (
                        <AnnouncementCard key={item.id} item={item} base="/school" />
                    ))}
                </div>
            )}
        </section>
    );
}

function UpcomingPanel({ upcoming }) {
    return (
        <section className="panel">
            <div className="flex items-center justify-between">
                <h2 className="panel-title">Coming up</h2>
                <Link href="/school/calendar" className="inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline">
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
    );
}

/** Where the lower panels will appear while today's figures and lists load. */
function LowerSkeleton() {
    return (
        <>
            <SkeletonCards className="mb-5" />
            <div className="grid gap-5 xl:grid-cols-2">
                <SkeletonPanel title="School fees" rows={2} />
                <SkeletonPanel title="Coming up" />
                <SkeletonPanel title="Announcements" />
                <SkeletonPanel title="Recent activity" />
            </div>
        </>
    );
}

/**
 * The year, term and set-up notice arrive with the page. Today's attendance, coming dates, the summary and announcements
 * are deferred props: the browser loads them in one request once the page is shown, with placeholders meanwhile.
 */
export default function SchoolDashboard({ setup, academic, financeFocused = false, attendance, upcoming, summary, announcements }) {
    const { year, term, can } = academic;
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
            {financeFocused && (
                <section className="panel mb-5 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 className="panel-title">Your finance workspace</h2>
                        <p className="text-sm text-muted-foreground">Collections, invoices, expenses, refunds and finance reports.</p>
                    </div>
                    <Button asChild>
                        <Link href="/school/finance">
                            <Wallet className="size-4" /> Open finance
                        </Link>
                    </Button>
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
                {can.viewAttendance && (
                    <Deferred
                        data="attendance"
                        fallback={
                            <>
                                <SkeletonCard />
                                <SkeletonCard />
                            </>
                        }
                    >
                        {() =>
                            attendance && (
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
                            )
                        }
                    </Deferred>
                )}
            </div>
            <Deferred data={['attendance', 'upcoming', 'summary', 'announcements']} fallback={<LowerSkeleton />}>
                {() => (
                    <>
                        <PeopleRow summary={summary} />
                        <div className="grid gap-5 xl:grid-cols-2">
                            {summary.fees && <FeesPanel fees={summary.fees} />}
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
                            {upcoming && <UpcomingPanel upcoming={upcoming} />}
                            <AnnouncementsPanel announcements={announcements} />
                            {summary.activity && <ActivityPanel activity={summary.activity} />}
                        </div>
                    </>
                )}
            </Deferred>
        </>
    );
}
