import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

import { PageErrors } from '@/components/academics/page-errors';
import { TextareaField } from '@/components/forms/fields';
import { FormDialog } from '@/components/people/form-dialog';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { StatusBadge } from '@/components/shared/status-badge';
import { TabList } from '@/components/shared/tab-list';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';
import { formatDate } from '@/utils/format';

const TABS = { Summary: 'summary', 'By class': 'class', 'By subject': 'subject' };
const dash = (v) => (v === null || v === undefined ? '—' : v);

function Cell({ result }) {
    if (!result) return <span className="text-muted-foreground">—</span>;
    if (result.exempt) return <span className="text-xs text-muted-foreground">Exempt</span>;

    return (
        <span className={result.complete ? '' : 'text-warning'} title={result.complete ? undefined : 'Missing marks'}>
            {dash(result.score)}
            {result.grade && <span className="ml-1 text-xs font-semibold">{result.grade}</span>}
        </span>
    );
}

function Stats({ stats }) {
    return (
        <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
            <StatCard label="Results" value={stats.count} hint={stats.incomplete ? `${stats.incomplete} incomplete` : 'All complete'} />
            <StatCard label="Mean" value={dash(stats.mean)} />
            <StatCard label="Highest" value={dash(stats.highest)} />
            <StatCard label="Lowest" value={dash(stats.lowest)} />
            <StatCard label="Pass rate" value={stats.passRate === null ? '—' : `${stats.passRate}%`} />
        </div>
    );
}

function PublishDialog({ examination, readiness }) {
    const form = useForm({ override_reason: '' });
    const blocked = readiness.ungraded > 0 || readiness.results === 0 || (!readiness.ready && !readiness.overrideAllowed);

    return (
        <FormDialog
            trigger={<Button disabled={blocked}>Publish results</Button>}
            title="Publish results?"
            description="Results are calculated from the entered marks and the grading system, saved as a new version, and draft report cards are created. Teachers see results only for their classes."
            submitLabel="Publish"
            processing={form.processing}
            onSubmit={(close) => form.post(`/school/examinations/${examination.id}/publish`, { onSuccess: close })}
        >
            {!readiness.ready && (
                <TextareaField
                    id="override_reason"
                    label="Reason for publishing incomplete results"
                    rows={3}
                    maxLength={500}
                    hint={readiness.problem}
                    value={form.data.override_reason}
                    onChange={(v) => form.setData('override_reason', v)}
                    error={form.errors.override_reason ?? form.errors.publish}
                />
            )}
            {readiness.ready && form.errors.publish && <p className="text-sm text-destructive">{form.errors.publish}</p>}
        </FormDialog>
    );
}

export default function Results({ examination, view, filters, published, sheet, readiness, history, classes, subjects, can }) {
    const action = useAction();
    const [state, setState] = useState(filters);
    const streams = classes.find((c) => c.value === state.class)?.streams ?? [];
    const go = (patch) => {
        const next = { ...state, ...patch };
        setState(next);
        router.get(
            `/school/examinations/${examination.id}/results`,
            Object.fromEntries(Object.entries({ view, ...next }).filter(([, v]) => v !== '')),
            { preserveState: true, preserveScroll: true },
        );
    };
    const setTab = (label) =>
        router.get(
            `/school/examinations/${examination.id}/results`,
            {
                view: TABS[label],
                ...(TABS[label] === 'class' && state.class ? { class: state.class, stream: state.stream } : {}),
                ...(TABS[label] === 'subject' && state.subject ? { subject: state.subject } : {}),
            },
            { preserveScroll: true },
        );

    return (
        <>
            <Head title={`Results · ${examination.name}`} />
            <PageHeader
                title={`Results · ${examination.name}`}
                description={`${examination.type} · ${examination.term} · graded with ${examination.gradingSystem}`}
                breadcrumbs={[
                    { title: 'Examinations', href: '/school/examinations' },
                    { title: examination.name, href: `/school/examinations/${examination.id}` },
                    { title: 'Results' },
                ]}
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        <StatusBadge value={examination.status} />
                        {can.reportCards && (
                            <Button variant="outline" asChild>
                                <Link href={`/school/examinations/${examination.id}/report-cards`}>Report cards</Link>
                            </Button>
                        )}
                        {can.publish && readiness && <PublishDialog examination={examination} readiness={readiness} />}
                        {can.withdraw && (
                            <ConfirmDialog
                                trigger={<Button variant="outline">Withdraw results</Button>}
                                title="Withdraw the published results?"
                                description="Results and report cards are withdrawn (kept as history) and marks can be corrected. Publishing again creates a new version. Give a reason of at least 10 characters."
                                confirmLabel="Withdraw"
                                destructive
                                requireReason
                                processing={action.processing}
                                error={action.error}
                                onConfirm={(reason, close) =>
                                    action.run(`/school/examinations/${examination.id}/withdraw`, { reason }, close)
                                }
                            />
                        )}
                    </div>
                }
            />
            <PageErrors except={['override_reason', 'publish', 'reason']} />

            {readiness && (
                <section className="panel mb-5">
                    <h2 className="panel-title">Ready to publish?</h2>
                    <p className="mt-1 text-sm">
                        {readiness.ready ? 'Every paper is submitted and every result is complete.' : readiness.problem}
                        {!readiness.ready &&
                            (readiness.overrideAllowed
                                ? ' The school policy allows publishing incomplete results with a reason.'
                                : ' The school policy requires complete results.')}
                    </p>
                    {readiness.ungraded > 0 && (
                        <p className="mt-2 text-sm text-destructive">
                            {readiness.ungraded} scores (for example {readiness.ungradedExample}) are not covered by any grade. Fix the
                            grading system's ranges before publishing.
                        </p>
                    )}
                    <div className="table-wrap mt-3">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Paper</th>
                                    <th>Students</th>
                                    <th>Complete</th>
                                    <th>Missing marks</th>
                                    <th>Submitted</th>
                                </tr>
                            </thead>
                            <tbody>
                                {readiness.papers.map((p) => (
                                    <tr key={p.id}>
                                        <td>{p.label}</td>
                                        <td>{p.students}</td>
                                        <td>{p.complete}</td>
                                        <td className={p.missingMarks ? 'text-destructive' : ''}>{p.missingMarks}</td>
                                        <td>
                                            <StatusBadge value={p.submitted ? 'submitted' : 'pending'} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <p className="mt-3 text-xs text-muted-foreground">Individual results are not shown before publication.</p>
                </section>
            )}

            {!published ? (
                !readiness && (
                    <EmptyState
                        title="Results are not published"
                        description="Results appear here once someone authorised publishes them."
                    />
                )
            ) : (
                <section className="panel !p-0">
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b p-4">
                        <TabList
                            tabs={Object.keys(TABS)}
                            value={Object.keys(TABS).find((k) => TABS[k] === view)}
                            onChange={setTab}
                            label="Results view"
                        />
                        <div className="flex flex-wrap gap-2">
                            {view === 'class' && (
                                <>
                                    <FilterSelect
                                        label="Choose a class"
                                        value={state.class}
                                        options={classes}
                                        onChange={(v) => go({ class: v, stream: '' })}
                                    />
                                    {streams.length > 0 && (
                                        <FilterSelect
                                            label="All streams"
                                            value={state.stream}
                                            options={streams}
                                            onChange={(v) => go({ stream: v })}
                                        />
                                    )}
                                </>
                            )}
                            {view === 'subject' && (
                                <FilterSelect
                                    label="Choose a subject"
                                    value={state.subject}
                                    options={subjects}
                                    onChange={(v) => go({ subject: v })}
                                />
                            )}
                        </div>
                    </div>
                    <div className="p-4">
                        {sheet === null ? (
                            <EmptyState title={view === 'class' ? 'Choose a class' : 'Choose a subject'} />
                        ) : (
                            <>
                                {sheet.publication && (
                                    <p className="mb-3 text-xs text-muted-foreground">
                                        Version {sheet.publication.version}, published {formatDate(sheet.publication.publishedAt, true)}
                                        {sheet.publication.incomplete && ' · incomplete results were published with a reason'}
                                    </p>
                                )}
                                <Stats stats={view === 'summary' ? sheet.overall : sheet.stats} />
                                {view === 'summary' && (
                                    <div className="table-wrap">
                                        <table className="data-table">
                                            <thead>
                                                <tr>
                                                    <th>Class</th>
                                                    <th>Subject</th>
                                                    <th>Results</th>
                                                    <th>Mean</th>
                                                    <th>Highest</th>
                                                    <th>Lowest</th>
                                                    <th>Pass rate</th>
                                                    <th>Grades</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {sheet.rows.map((r) => (
                                                    <tr key={`${r.classId}-${r.subjectId}`}>
                                                        <td>
                                                            <button
                                                                type="button"
                                                                className="font-medium hover:text-primary"
                                                                onClick={() =>
                                                                    router.get(`/school/examinations/${examination.id}/results`, {
                                                                        view: 'class',
                                                                        class: r.classId,
                                                                    })
                                                                }
                                                            >
                                                                {r.class}
                                                            </button>
                                                        </td>
                                                        <td>
                                                            <button
                                                                type="button"
                                                                className="hover:text-primary"
                                                                onClick={() =>
                                                                    router.get(`/school/examinations/${examination.id}/results`, {
                                                                        view: 'subject',
                                                                        subject: r.subjectId,
                                                                    })
                                                                }
                                                            >
                                                                {r.subject}
                                                            </button>
                                                        </td>
                                                        <td>{r.count}</td>
                                                        <td>{dash(r.mean)}</td>
                                                        <td>{dash(r.highest)}</td>
                                                        <td>{dash(r.lowest)}</td>
                                                        <td>{r.passRate === null ? '—' : `${r.passRate}%`}</td>
                                                        <td className="text-xs">
                                                            {Object.entries(r.grades)
                                                                .map(([g, n]) => `${g}: ${n}`)
                                                                .join(' · ')}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                )}
                                {view === 'class' && (
                                    <div className="table-wrap">
                                        <table className="data-table">
                                            <thead>
                                                <tr>
                                                    <th>Pos.</th>
                                                    <th>Student</th>
                                                    {sheet.subjects.map((s) => (
                                                        <th key={s.id} title={s.name}>
                                                            {s.code ?? s.name}
                                                        </th>
                                                    ))}
                                                    <th>Average</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {sheet.students.map((st) => (
                                                    <tr key={st.id}>
                                                        <td>{dash(st.position)}</td>
                                                        <td className="whitespace-nowrap">
                                                            <Link
                                                                href={`/school/results/students/${st.id}`}
                                                                className="font-medium hover:text-primary"
                                                            >
                                                                {st.name}
                                                            </Link>
                                                            <span className="block text-xs text-muted-foreground">
                                                                {st.admissionNumber}
                                                            </span>
                                                        </td>
                                                        {sheet.subjects.map((s) => (
                                                            <td key={s.id}>
                                                                <Cell result={st.results[s.id]} />
                                                            </td>
                                                        ))}
                                                        <td className="font-semibold">{dash(st.average)}</td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                )}
                                {view === 'subject' &&
                                    (sheet.classes.length === 0 ? (
                                        <EmptyState title="No results for this subject" />
                                    ) : (
                                        sheet.classes.map((c) => (
                                            <div key={c.class} className="mb-5">
                                                <h3 className="mb-2 text-sm font-semibold">
                                                    {c.class}{' '}
                                                    <span className="font-normal text-muted-foreground">
                                                        · mean {dash(c.stats.mean)} · pass rate{' '}
                                                        {c.stats.passRate === null ? '—' : `${c.stats.passRate}%`}
                                                    </span>
                                                </h3>
                                                <div className="table-wrap">
                                                    <table className="data-table">
                                                        <thead>
                                                            <tr>
                                                                <th>Pos.</th>
                                                                <th>Student</th>
                                                                <th>Score</th>
                                                                <th>Grade</th>
                                                                <th>Remark</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            {c.students.map((st) => (
                                                                <tr key={st.id}>
                                                                    <td>{dash(st.position)}</td>
                                                                    <td>{st.name}</td>
                                                                    <td>{st.exempt ? 'Exempt' : dash(st.score)}</td>
                                                                    <td>{dash(st.grade)}</td>
                                                                    <td>{dash(st.remark)}</td>
                                                                </tr>
                                                            ))}
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        ))
                                    ))}
                            </>
                        )}
                    </div>
                </section>
            )}

            {history.length > 0 && (
                <section className="panel mt-5">
                    <h2 className="panel-title">Publication history</h2>
                    <ul className="mt-3 space-y-2 text-sm">
                        {history.map((h) => (
                            <li key={h.version}>
                                <strong>Version {h.version}</strong> · published by {h.publishedBy ?? 'unknown'} on{' '}
                                {formatDate(h.publishedAt, true)}
                                {h.incomplete && <span className="text-warning"> · incomplete ({h.overrideReason})</span>}
                                {h.withdrawnAt && (
                                    <span className="text-muted-foreground">
                                        {' '}
                                        · withdrawn by {h.withdrawnBy ?? 'unknown'} on {formatDate(h.withdrawnAt, true)}:{' '}
                                        {h.withdrawalReason}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                </section>
            )}
        </>
    );
}
