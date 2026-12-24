import { Head, Link, router } from '@inertiajs/react';
import { Printer } from 'lucide-react';

import { TermSelect } from '@/components/academics/term-select';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { ProgressBar } from '@/components/shared/progress-bar';
import { StatCard } from '@/components/shared/stat-card';
import { TabList } from '@/components/shared/tab-list';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

const TITLES = {
    'student-attendance': 'Student attendance',
    'staff-attendance': 'Staff attendance',
    performance: 'Performance',
    promotions: 'Promotions',
    'teaching-load': 'Teaching load',
    timetable: 'Timetable coverage',
};
const dash = (v) => (v === null || v === undefined ? '—' : v);
const STATUSES = ['present', 'late', 'absent', 'excused', 'sick'];

function Rate({ value }) {
    if (value === null || value === undefined) return <span className="text-muted-foreground">—</span>;

    return (
        <div className="flex min-w-32 items-center gap-2">
            <ProgressBar value={value} warning={value < 80} label="Rate" />
            <span className="w-12 text-right text-xs">{value}%</span>
        </div>
    );
}

function Table({ head, children, empty }) {
    if (!children || children.length === 0) return <EmptyState title={empty ?? 'No records for these filters'} />;

    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        {head.map((h) => (
                            <th key={h}>{h}</th>
                        ))}
                    </tr>
                </thead>
                <tbody>{children}</tbody>
            </table>
        </div>
    );
}

export default function AcademicReports({ report, available, result, filters, termLabel, years, classes, subjects, examinations }) {
    const go = (patch) =>
        router.get(
            '/school/academic-reports',
            Object.fromEntries(Object.entries({ ...filters, report, ...patch }).filter(([, v]) => v !== '' && v !== null)),
            { preserveScroll: true, preserveState: true },
        );
    const streams = classes.find((c) => c.value === filters.class)?.streams ?? [];

    return (
        <>
            <Head title="Academic reports" />
            <PageHeader
                title="Academic reports"
                description="Calculated from the school's own registers, published results, promotions, assignments and timetables. Class reports follow your teaching scope."
                breadcrumbs={[{ title: 'Assessment' }, { title: 'Academic reports' }]}
                actions={
                    <Button variant="outline" onClick={() => window.print()}>
                        <Printer className="size-4" /> Print
                    </Button>
                }
            />
            <div className="mb-4 print:hidden">
                <TabList
                    tabs={available.map((r) => TITLES[r])}
                    value={TITLES[report]}
                    onChange={(title) =>
                        router.get('/school/academic-reports', {
                            report: Object.keys(TITLES).find((k) => TITLES[k] === title),
                            term: filters.term,
                        })
                    }
                    label="Report"
                />
            </div>
            <section className="panel !p-0">
                <div className="flex flex-wrap items-center gap-2 border-b p-4 print:hidden">
                    {['student-attendance', 'staff-attendance', 'teaching-load', 'timetable'].includes(report) && (
                        <TermSelect
                            years={years}
                            value={filters.term}
                            onChange={(v) => go({ term: v, from: '', to: '' })}
                            className="field !w-auto"
                        />
                    )}
                    {['student-attendance', 'staff-attendance'].includes(report) && (
                        <>
                            <input
                                type="date"
                                aria-label="From"
                                className="field !w-auto"
                                value={filters.from}
                                onChange={(e) => go({ from: e.target.value })}
                            />
                            <input
                                type="date"
                                aria-label="To"
                                className="field !w-auto"
                                value={filters.to}
                                onChange={(e) => go({ to: e.target.value })}
                            />
                        </>
                    )}
                    {['student-attendance', 'performance'].includes(report) && (
                        <FilterSelect
                            label="All classes"
                            value={filters.class}
                            options={classes}
                            onChange={(v) => go({ class: v, stream: '' })}
                        />
                    )}
                    {report === 'student-attendance' && streams.length > 0 && (
                        <FilterSelect label="All streams" value={filters.stream} options={streams} onChange={(v) => go({ stream: v })} />
                    )}
                    {report === 'performance' && (
                        <>
                            <select
                                aria-label="Examination"
                                className="field !w-auto"
                                value={filters.examination}
                                onChange={(e) => go({ examination: e.target.value })}
                            >
                                {examinations.length === 0 && <option value="">No published examinations</option>}
                                {examinations.map((e) => (
                                    <option key={e.value} value={e.value}>
                                        {e.label}
                                    </option>
                                ))}
                            </select>
                            <FilterSelect
                                label="All subjects"
                                value={filters.subject}
                                options={subjects}
                                onChange={(v) => go({ subject: v })}
                            />
                        </>
                    )}
                    {report === 'promotions' && (
                        <FilterSelect label="All years" value={filters.year} options={years} onChange={(v) => go({ year: v })} />
                    )}
                </div>
                <div className="p-4">
                    <h2 className="panel-title mb-3">
                        {TITLES[report]}
                        {termLabel && ['student-attendance', 'staff-attendance', 'teaching-load', 'timetable'].includes(report) && (
                            <span className="font-normal text-muted-foreground"> · {termLabel}</span>
                        )}
                    </h2>

                    {report === 'student-attendance' && (
                        <>
                            <Table head={['Class', 'Registers', ...STATUSES.map((s) => s[0].toUpperCase() + s.slice(1)), 'Rate']}>
                                {result.classes.map((c) => (
                                    <tr key={`${c.classId}-${c.streamId}`}>
                                        <td className="font-medium">
                                            <button
                                                type="button"
                                                className="hover:text-primary"
                                                onClick={() =>
                                                    go({ class: String(c.classId), stream: c.streamId ? String(c.streamId) : '' })
                                                }
                                            >
                                                {c.name}
                                            </button>
                                        </td>
                                        <td>{c.registers}</td>
                                        {STATUSES.map((s) => (
                                            <td key={s}>{c.counts[s] ?? 0}</td>
                                        ))}
                                        <td>
                                            <Rate value={c.rate} />
                                        </td>
                                    </tr>
                                ))}
                            </Table>
                            {result.students.length > 0 && (
                                <div className="mt-5">
                                    <h3 className="mb-2 text-sm font-semibold">Students</h3>
                                    <Table head={['Student', 'Registers', 'Absent', 'Late', 'Rate']}>
                                        {result.students.map((s) => (
                                            <tr key={s.id}>
                                                <td>
                                                    <Link
                                                        href={`/school/attendance/students/${s.id}`}
                                                        className="font-medium hover:text-primary"
                                                    >
                                                        {s.name}
                                                    </Link>
                                                    <span className="block text-xs text-muted-foreground">{s.admissionNumber}</span>
                                                </td>
                                                <td>{s.total}</td>
                                                <td>{s.counts.absent ?? 0}</td>
                                                <td>{s.counts.late ?? 0}</td>
                                                <td>
                                                    <Rate value={s.rate} />
                                                </td>
                                            </tr>
                                        ))}
                                    </Table>
                                </div>
                            )}
                        </>
                    )}

                    {report === 'staff-attendance' && (
                        <Table
                            head={['Name', 'Job title', 'Days recorded', ...STATUSES.map((s) => s[0].toUpperCase() + s.slice(1)), 'Rate']}
                        >
                            {result.map((s) => (
                                <tr key={s.id}>
                                    <td className="font-medium">
                                        {s.name}
                                        <span className="block text-xs text-muted-foreground">{s.staffNumber}</span>
                                    </td>
                                    <td>{s.jobTitle ?? '—'}</td>
                                    <td>{s.total}</td>
                                    {STATUSES.map((st) => (
                                        <td key={st}>{s.counts[st] ?? 0}</td>
                                    ))}
                                    <td>
                                        <Rate value={s.rate} />
                                    </td>
                                </tr>
                            ))}
                        </Table>
                    )}

                    {report === 'performance' &&
                        (result === null ? (
                            <EmptyState
                                title="No published results"
                                description="Performance reports use published examination results only."
                            />
                        ) : (
                            <>
                                <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                                    <StatCard label="Results" value={result.overall.count} />
                                    <StatCard label="Mean" value={dash(result.overall.mean)} featured />
                                    <StatCard
                                        label="Pass rate"
                                        value={result.overall.passRate === null ? '—' : `${result.overall.passRate}%`}
                                    />
                                    <StatCard label="Incomplete" value={result.overall.incomplete} />
                                </div>
                                <div className="grid gap-5 xl:grid-cols-2">
                                    <div>
                                        <h3 className="mb-2 text-sm font-semibold">By class</h3>
                                        <Table head={['Class', 'Subjects', 'Results', 'Mean', 'Pass rate']}>
                                            {result.byClass.map((c) => (
                                                <tr key={c.class}>
                                                    <td className="font-medium">{c.class}</td>
                                                    <td>{c.subjects}</td>
                                                    <td>{c.results}</td>
                                                    <td>{dash(c.mean)}</td>
                                                    <td>
                                                        <Rate value={c.passRate} />
                                                    </td>
                                                </tr>
                                            ))}
                                        </Table>
                                    </div>
                                    <div>
                                        <h3 className="mb-2 text-sm font-semibold">By subject</h3>
                                        <Table head={['Subject', 'Classes', 'Results', 'Mean', 'Pass rate']}>
                                            {result.bySubject.map((s) => (
                                                <tr key={s.subject}>
                                                    <td className="font-medium">{s.subject}</td>
                                                    <td>{s.classes}</td>
                                                    <td>{s.results}</td>
                                                    <td>{dash(s.mean)}</td>
                                                    <td>
                                                        <Rate value={s.passRate} />
                                                    </td>
                                                </tr>
                                            ))}
                                        </Table>
                                    </div>
                                </div>
                                <h3 className="mt-5 mb-2 text-sm font-semibold">Class and subject</h3>
                                <Table head={['Class', 'Subject', 'Results', 'Mean', 'Highest', 'Lowest', 'Pass rate']}>
                                    {result.rows.map((r) => (
                                        <tr key={`${r.classId}-${r.subjectId}`}>
                                            <td>{r.class}</td>
                                            <td>{r.subject}</td>
                                            <td>{r.count}</td>
                                            <td>{dash(r.mean)}</td>
                                            <td>{dash(r.highest)}</td>
                                            <td>{dash(r.lowest)}</td>
                                            <td>
                                                <Rate value={r.passRate} />
                                            </td>
                                        </tr>
                                    ))}
                                </Table>
                            </>
                        ))}

                    {report === 'promotions' && (
                        <Table
                            head={['When', 'Years', 'Class', 'Promoted', 'Repeating', 'Graduated', 'Left out', 'By']}
                            empty="No promotions recorded"
                        >
                            {result.map((b) => (
                                <tr key={b.id}>
                                    <td className="whitespace-nowrap">
                                        <Link href={`/school/promotions/${b.id}`} className="hover:text-primary">
                                            {formatDate(b.performedAt)}
                                        </Link>
                                    </td>
                                    <td className="whitespace-nowrap">
                                        {b.from} → {b.to}
                                    </td>
                                    <td>{b.class ?? 'All classes'}</td>
                                    <td>{b.promoted}</td>
                                    <td>{b.repeated}</td>
                                    <td>{b.graduated}</td>
                                    <td>{b.excluded}</td>
                                    <td>{b.performedBy ?? '—'}</td>
                                </tr>
                            ))}
                        </Table>
                    )}

                    {report === 'teaching-load' && (
                        <Table
                            head={['Teacher', 'Assignments', 'Classes', 'Subjects', 'Class teacher of', 'Lessons a week']}
                            empty="No active teachers"
                        >
                            {result.map((t) => (
                                <tr key={t.id}>
                                    <td>
                                        <Link href={`/school/teachers/${t.id}`} className="font-medium hover:text-primary">
                                            {t.name}
                                        </Link>
                                        <span className="block text-xs text-muted-foreground">{t.staffNumber}</span>
                                    </td>
                                    <td>{t.assignments}</td>
                                    <td>{t.classes.join(', ') || '—'}</td>
                                    <td>{t.subjects.join(', ') || '—'}</td>
                                    <td>{t.classTeacherOf.join(', ') || '—'}</td>
                                    <td>{t.lessonsPerWeek}</td>
                                </tr>
                            ))}
                        </Table>
                    )}

                    {report === 'timetable' && (
                        <Table
                            head={['Class', 'Lessons a week', 'Subjects', 'Lessons without a teacher']}
                            empty="No lessons on the timetable for this term"
                        >
                            {result.map((r) => (
                                <tr key={r.class}>
                                    <td className="font-medium">{r.class}</td>
                                    <td>{r.lessons}</td>
                                    <td>{r.subjects}</td>
                                    <td className={r.withoutTeacher ? 'text-warning' : ''}>{r.withoutTeacher}</td>
                                </tr>
                            ))}
                        </Table>
                    )}
                </div>
            </section>
        </>
    );
}
