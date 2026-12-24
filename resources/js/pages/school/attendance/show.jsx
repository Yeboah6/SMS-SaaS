import { Head, Link, useForm } from '@inertiajs/react';
import { useMemo, useState } from 'react';

import { PageErrors } from '@/components/academics/page-errors';
import { RegisterSheet } from '@/components/academics/register-sheet';
import { TextareaField } from '@/components/forms/fields';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/utils/format';

export default function RegisterShow({ register, students, statuses, can, session, corrections }) {
    const recorded = useMemo(
        () => Object.fromEntries(students.filter((s) => s.status).map((s) => [s.id, { status: s.status, remarks: s.remarks ?? '' }])),
        [students],
    );
    const [editing, setEditing] = useState(false);
    const form = useForm({ marks: recorded, reason: '' });
    const title = `${register.class.name}${register.stream ? ` ${register.stream.name}` : ''}`;
    const changed = Object.entries(form.data.marks).filter(
        ([id, m]) => recorded[id]?.status !== m.status || (recorded[id]?.remarks ?? '') !== (m.remarks ?? ''),
    );
    // Statuses the school no longer uses can still appear on old registers.
    const shown = [
        ...statuses,
        ...[...new Set(students.map((s) => s.status).filter((v) => v && !statuses.some((s) => s.value === v)))].map((v) => ({
            value: v,
            label: v,
        })),
    ];

    const submit = (e) => {
        e.preventDefault();
        form.transform((data) => ({ reason: data.reason, marks: Object.fromEntries(changed) })).put(`/school/attendance/${session.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                setEditing(false);
                form.setData('reason', '');
            },
        });
    };

    return (
        <>
            <Head title={`Register · ${title}`} />
            <PageHeader
                title={`Register · ${title}`}
                description={`${register.dateLabel} · ${register.term} · taken by ${session.takenBy ?? 'unknown'}${session.takenAt ? ` on ${formatDate(session.takenAt, true)}` : ''}`}
                breadcrumbs={[{ title: 'Class registers', href: '/school/attendance' }, { title: `${title} · ${register.date}` }]}
                actions={
                    can.correct && !editing ? (
                        <Button variant="outline" onClick={() => setEditing(true)}>
                            Correct register
                        </Button>
                    ) : null
                }
            />
            <PageErrors except={['marks', 'reason']} />
            <form onSubmit={submit}>
                <section className="panel !p-0">
                    <RegisterSheet
                        students={students}
                        statuses={shown}
                        marks={form.data.marks}
                        onChange={(marks) => form.setData('marks', marks)}
                        disabled={!editing}
                        errors={form.errors}
                        historyLinks={can.history}
                    />
                    {editing && (
                        <div className="space-y-3 border-t p-4">
                            <TextareaField
                                id="reason"
                                label="Reason for the correction"
                                maxLength={500}
                                rows={2}
                                value={form.data.reason}
                                onChange={(v) => form.setData('reason', v)}
                                error={form.errors.reason}
                                hint="Recorded with every changed mark, with your name and the time."
                            />
                            <div className="flex justify-end gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => {
                                        form.setData({ marks: recorded, reason: '' });
                                        setEditing(false);
                                    }}
                                >
                                    Cancel
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={form.processing || changed.length === 0 || form.data.reason.trim().length < 5}
                                >
                                    {form.processing ? 'Saving…' : `Save ${changed.length} correction${changed.length === 1 ? '' : 's'}`}
                                </Button>
                            </div>
                        </div>
                    )}
                </section>
            </form>
            <section className="panel mt-5">
                <h2 className="panel-title">Corrections</h2>
                {corrections.length === 0 ? (
                    <p className="mt-2 text-sm text-muted-foreground">
                        No corrections. {session.updatedBy ? `Last changed by ${session.updatedBy}.` : ''}
                    </p>
                ) : (
                    <div className="table-wrap mt-3">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Change</th>
                                    <th>Reason</th>
                                    <th>By</th>
                                    <th>When</th>
                                </tr>
                            </thead>
                            <tbody>
                                {corrections.map((c, i) => (
                                    <tr key={`${c.at}-${i}`}>
                                        <td>{c.student}</td>
                                        <td className="whitespace-nowrap">
                                            <StatusBadge value={c.from} /> → <StatusBadge value={c.to} />
                                        </td>
                                        <td>{c.reason}</td>
                                        <td>{c.by ?? '—'}</td>
                                        <td className="whitespace-nowrap">{formatDate(c.at, true)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
            <p className="mt-4 text-xs text-muted-foreground">
                <Link href={`/school/attendance?class=${register.class.id}`} className="hover:text-primary">
                    All registers of {register.class.name}
                </Link>
            </p>
        </>
    );
}
