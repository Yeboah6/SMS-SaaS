import { Head, Link, useForm } from '@inertiajs/react';
import { useMemo } from 'react';

import { PageErrors } from '@/components/academics/page-errors';
import { TextareaField } from '@/components/forms/fields';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';
import { formatDate } from '@/utils/format';

/** Weighted total of one student, for display while typing (the server recalculates on publication). */
function preview(components, marks) {
    let total = 0;
    let weight = 0;

    for (const c of components) {
        const m = marks[c.id];

        if (!m || (m.status === 'scored' && m.score === '')) return null;
        if (m.status === 'exempt') continue;
        weight += Number(c.weight);
        if (m.status === 'scored') total += (Number(m.score) / Number(c.maxScore)) * Number(c.weight);
    }

    return weight === 0 ? 'Exempt' : ((total * 100) / weight).toFixed(2);
}

export default function MarksSheet({ examination, paper, components, students, revisions, can }) {
    const initial = useMemo(
        () =>
            Object.fromEntries(
                students.map((s) => [
                    s.id,
                    Object.fromEntries(components.map((c) => [c.id, s.marks[c.id] ?? { status: 'scored', score: '' }])),
                ]),
            ),
        [students, components],
    );
    const form = useForm({ marks: initial, reason: '' });
    const action = useAction();
    const marks = form.data.marks;
    const setMark = (studentId, componentId, patch) =>
        form.setData('marks', {
            ...marks,
            [studentId]: { ...marks[studentId], [componentId]: { ...marks[studentId][componentId], ...patch } },
        });

    const changed = useMemo(() => {
        const out = {};

        for (const [studentId, row] of Object.entries(marks)) {
            for (const [componentId, m] of Object.entries(row)) {
                const before = initial[studentId][componentId];

                if (m.status !== before.status || String(m.score) !== String(before.score)) {
                    if (m.status === 'scored' && m.score === '' && !students.find((s) => s.id === studentId)?.marks[componentId]) continue;
                    out[studentId] = {
                        ...(out[studentId] ?? {}),
                        [componentId]: m.status === 'scored' ? { status: 'scored', score: m.score } : { status: m.status },
                    };
                }
            }
        }

        return out;
    }, [marks, initial, students]);
    const changedCount = Object.values(changed).reduce((n, row) => n + Object.keys(row).length, 0);
    const missing = Object.values(marks).reduce(
        (n, row) => n + Object.values(row).filter((m) => m.status === 'scored' && m.score === '').length,
        0,
    );

    const save = (e) => {
        e.preventDefault();
        form.transform((data) => ({ marks: changed, reason: can.needsReason ? data.reason : null })).put(
            `/school/examinations/${examination.id}/papers/${paper.id}/marks`,
            {
                preserveScroll: true,
                onSuccess: () => form.setData('reason', ''),
            },
        );
    };

    return (
        <>
            <Head title={`Marks · ${paper.label}`} />
            <PageHeader
                title={`Marks · ${paper.label}`}
                description={`${examination.name} · ${examination.term}${paper.marksTeacher ? ` · marks by ${paper.marksTeacher}` : ''}`}
                breadcrumbs={[
                    { title: 'Examinations', href: '/school/examinations' },
                    { title: examination.name, href: `/school/examinations/${examination.id}` },
                    { title: paper.label },
                ]}
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        <StatusBadge value={paper.marksStatus} />
                        {can.submit && (
                            <ConfirmDialog
                                trigger={<Button disabled={changedCount > 0}>Submit marks</Button>}
                                title="Submit these marks?"
                                description="Every student needs a score, or to be marked absent or exempt, for every component. After submitting, changes are corrections that need a reason."
                                confirmLabel="Submit"
                                processing={action.processing}
                                error={action.error}
                                onConfirm={(_, close) =>
                                    action.run(`/school/examinations/${examination.id}/papers/${paper.id}/submit`, {}, close)
                                }
                            />
                        )}
                        {can.reopen && (
                            <ConfirmDialog
                                trigger={<Button variant="outline">Return for changes</Button>}
                                title="Return these marks for changes?"
                                description="The paper goes back to pending so its marks can be changed and submitted again."
                                confirmLabel="Return"
                                requireReason
                                processing={action.processing}
                                error={action.error}
                                onConfirm={(reason, close) =>
                                    action.run(`/school/examinations/${examination.id}/papers/${paper.id}/reopen`, { reason }, close)
                                }
                            />
                        )}
                    </div>
                }
            />
            {examination.status !== 'open' && (
                <div className="panel mb-4 text-sm text-muted-foreground">
                    {examination.status === 'published'
                        ? 'Results are published, so marks are locked. Withdrawing the results reopens marks for correction.'
                        : 'Marks entry has not been opened for this examination.'}
                </div>
            )}
            {paper.marksStatus === 'submitted' && paper.submittedBy && (
                <p className="mb-3 text-xs text-muted-foreground">
                    Submitted by {paper.submittedBy} on {formatDate(paper.submittedAt, true)}.
                </p>
            )}
            <PageErrors except={['reason']} />
            <form onSubmit={save}>
                <section className="panel !p-0">
                    {students.length === 0 ? (
                        <EmptyState
                            title="No students"
                            description="Students enrolled in the class (or stream) during the examination appear here."
                        />
                    ) : (
                        <div className="table-wrap">
                            <table className="data-table">
                                <thead>
                                    <tr>
                                        <th>Student</th>
                                        {components.map((c) => (
                                            <th key={c.id} className="min-w-40">
                                                {c.name}
                                                <span className="block text-[11px] font-normal text-muted-foreground">
                                                    out of {c.maxScore} · {c.weight}%
                                                </span>
                                            </th>
                                        ))}
                                        <th>Total %</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {students.map((s) => (
                                        <tr key={s.id}>
                                            <td className="whitespace-nowrap">
                                                <span className="font-medium">{s.name}</span>
                                                <span className="block text-xs text-muted-foreground">
                                                    {s.admissionNumber}
                                                    {s.enrolmentStatus !== 'active' && ` · ${s.enrolmentStatus}`}
                                                </span>
                                            </td>
                                            {components.map((c) => {
                                                const m = marks[s.id][c.id];
                                                const error =
                                                    form.errors[`marks.${s.id}.${c.id}`] ?? form.errors[`marks.${s.id}.${c.id}.score`];

                                                return (
                                                    <td key={c.id}>
                                                        <div className="flex items-center gap-1">
                                                            <input
                                                                type="number"
                                                                inputMode="decimal"
                                                                min="0"
                                                                max={c.maxScore}
                                                                step="0.01"
                                                                aria-label={`${s.name} ${c.name}`}
                                                                className={`field !w-20 ${error ? 'border-destructive' : ''}`}
                                                                disabled={!can.edit || m.status !== 'scored'}
                                                                value={m.status === 'scored' ? m.score : ''}
                                                                onChange={(e) =>
                                                                    setMark(s.id, c.id, { status: 'scored', score: e.target.value })
                                                                }
                                                            />
                                                            <select
                                                                aria-label={`${s.name} ${c.name} status`}
                                                                className="field !w-24 !px-2 text-xs"
                                                                disabled={!can.edit}
                                                                value={m.status}
                                                                onChange={(e) =>
                                                                    setMark(s.id, c.id, {
                                                                        status: e.target.value,
                                                                        score: e.target.value === 'scored' ? m.score : '',
                                                                    })
                                                                }
                                                            >
                                                                <option value="scored">Score</option>
                                                                <option value="absent">Absent</option>
                                                                <option value="exempt">Exempt</option>
                                                            </select>
                                                        </div>
                                                        {error && <span className="text-xs text-destructive">{error}</span>}
                                                    </td>
                                                );
                                            })}
                                            <td className="font-medium">{preview(components, marks[s.id]) ?? '—'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    {can.edit && students.length > 0 && (
                        <div className="space-y-3 border-t p-4">
                            {can.needsReason && (
                                <TextareaField
                                    id="reason"
                                    label="Reason for the correction"
                                    maxLength={500}
                                    rows={2}
                                    hint="These marks were submitted, so changes are recorded as corrections with your reason."
                                    value={form.data.reason}
                                    onChange={(v) => form.setData('reason', v)}
                                    error={form.errors.reason}
                                />
                            )}
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <p className="text-xs text-muted-foreground">
                                    {changedCount} unsaved {changedCount === 1 ? 'change' : 'changes'} · {missing}{' '}
                                    {missing === 1 ? 'mark' : 'marks'} still blank. Absent counts as 0; exempt leaves the component out.
                                </p>
                                <div className="flex gap-2">
                                    <Button variant="outline" asChild>
                                        <Link href={`/school/examinations/${examination.id}`}>Back</Link>
                                    </Button>
                                    <Button
                                        type="submit"
                                        disabled={
                                            form.processing || changedCount === 0 || (can.needsReason && form.data.reason.trim().length < 5)
                                        }
                                    >
                                        {form.processing ? 'Saving…' : 'Save marks'}
                                    </Button>
                                </div>
                            </div>
                        </div>
                    )}
                </section>
            </form>
            {revisions.length > 0 && (
                <section className="panel mt-5">
                    <h2 className="panel-title">Changes to entered marks</h2>
                    <div className="table-wrap mt-3">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Component</th>
                                    <th>Change</th>
                                    <th>Reason</th>
                                    <th>By</th>
                                    <th>When</th>
                                </tr>
                            </thead>
                            <tbody>
                                {revisions.map((r, i) => (
                                    <tr key={`${r.at}-${i}`}>
                                        <td>{r.student}</td>
                                        <td>{r.component}</td>
                                        <td className="whitespace-nowrap">
                                            {r.from} → {r.to}
                                        </td>
                                        <td>{r.reason ?? '—'}</td>
                                        <td>{r.by ?? '—'}</td>
                                        <td className="whitespace-nowrap">{formatDate(r.at, true)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}
        </>
    );
}
