import { Head, Link, usePage } from '@inertiajs/react';
import { Bell, CalendarDays, CheckCircle2, ClipboardCheck, FileText, Megaphone } from 'lucide-react';

import { AnnouncementCard } from '@/components/communication/inbox';
import { Money } from '@/components/finance/shared';
import { ExamList } from '@/components/portal/learner-view';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { Badge } from '@/components/ui/badge';
import { formatDate, formatRelative } from '@/utils/format';

function Panel({ title, action, children }) {
    return (
        <section className="panel">
            <div className="mb-3 flex items-center justify-between gap-2">
                <h2 className="panel-title">{title}</h2>
                {action}
            </div>
            {children}
        </section>
    );
}

function MoreLink({ href, children }) {
    return (
        <Link href={href} className="text-xs font-medium text-primary hover:underline">
            {children}
        </Link>
    );
}

function TeacherSection({ teacher }) {
    const lessons = teacher.timetable?.todayLessons ?? [];
    const periods = Object.fromEntries((teacher.timetable?.periods ?? []).map((p) => [p.id, p]));

    return (
        <>
            <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard label="My classes" value={teacher.classes.length} featured />
                <StatCard label="Lessons today" value={lessons.length} />
                <StatCard label="Registers to take" value={teacher.attendance.filter((t) => !t.taken).length} />
                <StatCard label="Mark sheets waiting" value={teacher.pendingMarks.length} />
            </div>
            <div className="mb-5 grid gap-5 xl:grid-cols-2">
                <Panel title="Today's lessons" action={<MoreLink href="/portal/teaching/timetable">Timetable</MoreLink>}>
                    {lessons.length === 0 ? (
                        <p className="text-sm text-muted-foreground">No lessons on your timetable today.</p>
                    ) : (
                        <ul className="divide-y">
                            {lessons
                                .slice()
                                .sort((a, b) => (periods[a.period]?.startsAt ?? '').localeCompare(periods[b.period]?.startsAt ?? ''))
                                .map((l) => (
                                    <li key={l.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                        <div>
                                            <p className="font-medium">{l.subject}</p>
                                            <p className="text-xs text-muted-foreground">
                                                {l.class}
                                                {l.room ? ` · ${l.room}` : ''}
                                            </p>
                                        </div>
                                        <span className="text-xs text-muted-foreground">
                                            {periods[l.period]?.startsAt}–{periods[l.period]?.endsAt}
                                        </span>
                                    </li>
                                ))}
                        </ul>
                    )}
                </Panel>
                <Panel title="Attendance today">
                    {teacher.attendance.length === 0 ? (
                        <p className="text-sm text-muted-foreground">You are not class teacher of any class.</p>
                    ) : (
                        <ul className="divide-y">
                            {teacher.attendance.map((task) => (
                                <li key={task.href} className="flex items-center justify-between gap-3 py-2 text-sm">
                                    <span className="font-medium">{task.name}</span>
                                    {task.taken ? (
                                        <span className="flex items-center gap-1 text-xs text-success">
                                            <CheckCircle2 className="size-3.5" /> Taken
                                        </span>
                                    ) : (
                                        <Link
                                            href={task.href}
                                            className="flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                                        >
                                            <ClipboardCheck className="size-3.5" /> Take register
                                        </Link>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
                <Panel title="Marks to enter">
                    {teacher.pendingMarks.length === 0 ? (
                        <p className="text-sm text-muted-foreground">No mark sheets are waiting for you.</p>
                    ) : (
                        <ul className="divide-y">
                            {teacher.pendingMarks.map((sheet) => (
                                <li key={sheet.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                                    <div className="min-w-0">
                                        <Link href={sheet.href} className="block truncate font-medium hover:text-primary">
                                            {sheet.subject} · {sheet.class}
                                        </Link>
                                        <p className="text-xs text-muted-foreground">{sheet.examination}</p>
                                    </div>
                                    <FileText className="size-4 shrink-0 text-muted-foreground" />
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
                <Panel title="Coming examinations">
                    <ExamList papers={teacher.examinations} />
                </Panel>
            </div>
        </>
    );
}

function ChildCard({ child }) {
    const { profile, attendance, fees, examinations } = child;

    return (
        <section className="panel">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <Link href={`/portal/children/${profile.id}`} className="text-lg font-semibold hover:text-primary">
                        {profile.name}
                    </Link>
                    <p className="text-xs text-muted-foreground">
                        {profile.class ?? 'Not enrolled'} · {profile.admissionNumber}
                    </p>
                </div>
                <Link href={`/portal/children/${profile.id}`} className="text-xs font-medium text-primary hover:underline">
                    Open record
                </Link>
            </div>
            <div className="mt-4 grid gap-3 sm:grid-cols-2">
                <StatCard
                    label="Attendance this term"
                    value={attendance.rate === null ? '—' : `${attendance.rate}%`}
                    hint={attendance.total ? `${attendance.attended} of ${attendance.total} days` : 'No registers yet'}
                />
                <StatCard
                    label="Fee balance"
                    value={<Money value={fees.balance} currency={fees.currency} />}
                    hint={fees.openInvoices ? `${fees.openInvoices} unpaid invoice(s)` : 'Nothing unpaid'}
                />
            </div>
            {examinations.length > 0 && (
                <div className="mt-4">
                    <p className="mb-1 text-xs font-medium text-muted-foreground">Coming examinations</p>
                    <ExamList papers={examinations} />
                </div>
            )}
        </section>
    );
}

/**
 * Portal home: what applies to the member in this school (teaching, children, own record), their latest
 * announcements and notifications, and the school's coming dates.
 */
export default function PortalHome({ teacher, children, student, announcements, notifications, events }) {
    const { auth } = usePage().props;
    const nothing = !teacher && children.length === 0 && !student;

    return (
        <>
            <Head title="Portal" />
            <PageHeader
                title={`Welcome, ${auth.user?.name?.split(' ')[0] ?? ''}`}
                description="Your school at a glance."
                breadcrumbs={[{ title: 'Portal' }, { title: 'Home' }]}
            />
            {nothing && (
                <section className="panel mb-5">
                    <EmptyState
                        title="Nothing linked to your account yet"
                        description="When the school links your account to a staff record, your children or your student record, it appears here."
                    />
                </section>
            )}
            {teacher && <TeacherSection teacher={teacher} />}
            {children.length > 0 && (
                <div className="mb-5 grid gap-5 xl:grid-cols-2">
                    {children.map((child) => (
                        <ChildCard key={child.profile.id} child={child} />
                    ))}
                </div>
            )}
            {student && (
                <div className="mb-5 grid gap-5 xl:grid-cols-2">
                    <Panel title="My attendance this term" action={<MoreLink href="/portal/my">My record</MoreLink>}>
                        <p className="text-3xl font-semibold">{student.attendance.rate === null ? '—' : `${student.attendance.rate}%`}</p>
                        <p className="text-xs text-muted-foreground">
                            {student.attendance.total
                                ? `${student.attendance.attended} of ${student.attendance.total} days`
                                : 'No registers yet'}
                        </p>
                    </Panel>
                    <Panel title="Coming examinations">
                        <ExamList papers={student.examinations} />
                    </Panel>
                </div>
            )}
            <div className="grid gap-5 xl:grid-cols-3">
                <Panel title="Announcements" action={<MoreLink href="/portal/announcements">All</MoreLink>}>
                    {announcements.length === 0 ? (
                        <p className="flex items-center gap-2 text-sm text-muted-foreground">
                            <Megaphone className="size-4" /> No announcements yet.
                        </p>
                    ) : (
                        <div className="grid gap-2">
                            {announcements.map((item) => (
                                <AnnouncementCard key={item.id} item={item} base="/portal" />
                            ))}
                        </div>
                    )}
                </Panel>
                <Panel title="Notifications" action={<MoreLink href="/portal/notifications">All</MoreLink>}>
                    {notifications.length === 0 ? (
                        <p className="flex items-center gap-2 text-sm text-muted-foreground">
                            <Bell className="size-4" /> You are all caught up.
                        </p>
                    ) : (
                        <ul className="divide-y">
                            {notifications.map((n) => (
                                <li key={n.id} className="py-2 text-sm">
                                    <div className="flex items-center gap-2">
                                        {!n.read && <span className="unread-dot" aria-label="Unread" />}
                                        <p className="truncate font-medium">{n.title}</p>
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        {n.categoryLabel} · {formatRelative(n.createdAt)}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
                <Panel title="Coming up">
                    {events.length === 0 ? (
                        <p className="flex items-center gap-2 text-sm text-muted-foreground">
                            <CalendarDays className="size-4" /> Nothing in the next 30 days.
                        </p>
                    ) : (
                        <ul className="divide-y">
                            {events.map((e) => (
                                <li key={`${e.kind}-${e.title}-${e.date}`} className="flex items-center justify-between gap-3 py-2 text-sm">
                                    <div className="min-w-0">
                                        <p className="truncate font-medium">{e.title}</p>
                                        <p className="text-xs text-muted-foreground">
                                            {e.label}
                                            {e.closed && (
                                                <Badge variant="warning" className="ml-2">
                                                    School closed
                                                </Badge>
                                            )}
                                        </p>
                                    </div>
                                    <span className="shrink-0 text-xs text-muted-foreground">{formatDate(e.date)}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>
        </>
    );
}
