import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';

import { PageErrors } from '@/components/academics/page-errors';
import { TextareaField } from '@/components/forms/fields';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatCard } from '@/components/shared/stat-card';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

export default function PromotionPreview({ from, to, class: klass, students, classes, policy, decisions }) {
    const [confirming, setConfirming] = useState(false);
    const form = useForm({
        from_academic_year_id: from.id,
        to_academic_year_id: to.id,
        school_class_id: klass?.id ?? '',
        notes: '',
        decisions: students.map((s) => ({
            enrolment: s.enrolment,
            decision: s.decision,
            school_class_id: s.decision === 'promoted' && s.targetClassId ? String(s.targetClassId) : '',
            class_stream_id:
                s.decision === 'promoted' && s.targetStreamId
                    ? String(s.targetStreamId)
                    : s.decision === 'repeated' && s.streamId
                      ? String(s.streamId)
                      : '',
            reason: s.ineligibleReason ?? (s.flags.length ? s.flags.join('; ') : ''),
        })),
    });
    const rows = form.data.decisions;
    const setRow = (i, patch) =>
        form.setData(
            'decisions',
            rows.map((r, j) => (j === i ? { ...r, ...patch } : r)),
        );
    const counts = rows.reduce((acc, r) => ({ ...acc, [r.decision]: (acc[r.decision] ?? 0) + 1 }), {});
    const streamsOf = (id) => classes.find((c) => String(c.id) === String(id))?.streams ?? [];
    const eligible = students.filter((s) => s.eligible).length;
    const flagged = students.filter((s) => s.eligible && s.flags.length > 0).length;

    const changeDecision = (i, student, decision) =>
        setRow(i, {
            decision,
            school_class_id: decision === 'promoted' ? String(student.targetClassId ?? '') : '',
            class_stream_id:
                decision === 'promoted'
                    ? String(student.targetStreamId ?? '')
                    : decision === 'repeated'
                      ? String(student.streamId ?? '')
                      : '',
        });

    const submit = () =>
        form.post('/school/promotions', {
            onFinish: () => setConfirming(false),
        });

    return (
        <>
            <Head title="Promotion preview" />
            <PageHeader
                title={`Promotion preview: ${from.name} → ${to.name}`}
                description={`${klass ? klass.name : 'All classes'}. Nothing changes until you confirm.${policy.minimumAverage ? ` Minimum average ${policy.minimumAverage}%.` : ''}${policy.minimumAttendance ? ` Minimum attendance ${policy.minimumAttendance}%.` : ''}`}
                breadcrumbs={[{ title: 'Promotions', href: '/school/promotions' }, { title: 'Preview' }]}
            />
            <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard label="Students" value={students.length} />
                <StatCard label="Eligible" value={eligible} featured />
                <StatCard label="Ineligible" value={students.length - eligible} hint="Already in the target year" />
                <StatCard label="Need a decision" value={flagged} hint="Below the school's minimums or suspended" />
            </div>
            <PageErrors except={['notes']} />
            {students.length === 0 ? (
                <div className="panel">
                    <EmptyState
                        title="No active enrolments"
                        description={`No student is actively enrolled in ${from.name}${klass ? ` in ${klass.name}` : ''}.`}
                    />
                </div>
            ) : (
                <section className="panel !p-0">
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Student</th>
                                    <th>Now</th>
                                    <th>Average</th>
                                    <th>Attendance</th>
                                    <th>Decision</th>
                                    <th>Into</th>
                                    <th>Reason</th>
                                </tr>
                            </thead>
                            <tbody>
                                {students.map((s, i) => {
                                    const row = rows[i];
                                    const targetStreams =
                                        row.decision === 'promoted'
                                            ? streamsOf(row.school_class_id)
                                            : row.decision === 'repeated'
                                              ? streamsOf(s.classId)
                                              : [];
                                    const error = form.errors[`decisions.${i}.decision`] ?? form.errors[`decisions.${i}.enrolment`];

                                    return (
                                        <tr
                                            key={s.enrolment}
                                            className={!s.eligible ? 'opacity-70' : s.flags.length ? 'bg-warning-soft' : ''}
                                        >
                                            <td className="whitespace-nowrap">
                                                <span className="font-medium">{s.name}</span>
                                                <span className="block text-xs text-muted-foreground">{s.admissionNumber}</span>
                                                {s.flags.map((flag) => (
                                                    <span key={flag} className="block text-xs text-warning">
                                                        {flag}
                                                    </span>
                                                ))}
                                                {s.ineligibleReason && (
                                                    <span className="block text-xs text-destructive">{s.ineligibleReason}</span>
                                                )}
                                                {error && <span className="block text-xs text-destructive">{error}</span>}
                                            </td>
                                            <td className="whitespace-nowrap">
                                                {s.class}
                                                {s.stream ? ` ${s.stream}` : ''}
                                            </td>
                                            <td>{s.average ?? '—'}</td>
                                            <td>{s.attendance === null ? '—' : `${s.attendance}%`}</td>
                                            <td>
                                                <select
                                                    aria-label={`Decision for ${s.name}`}
                                                    className="field !w-36"
                                                    value={row.decision}
                                                    disabled={!s.eligible}
                                                    onChange={(e) => changeDecision(i, s, e.target.value)}
                                                >
                                                    {decisions.map((d) => (
                                                        <option key={d.value} value={d.value}>
                                                            {d.label}
                                                        </option>
                                                    ))}
                                                </select>
                                            </td>
                                            <td>
                                                <div className="flex gap-1">
                                                    {row.decision === 'promoted' && (
                                                        <select
                                                            aria-label={`Class for ${s.name}`}
                                                            className="field !w-32"
                                                            value={row.school_class_id}
                                                            onChange={(e) =>
                                                                setRow(i, { school_class_id: e.target.value, class_stream_id: '' })
                                                            }
                                                        >
                                                            <option value="">Choose…</option>
                                                            {classes
                                                                .filter((c) => c.id !== s.classId)
                                                                .map((c) => (
                                                                    <option key={c.id} value={c.id}>
                                                                        {c.name}
                                                                    </option>
                                                                ))}
                                                        </select>
                                                    )}
                                                    {row.decision === 'repeated' && <span className="py-2 text-xs">{s.class}</span>}
                                                    {targetStreams.length > 0 && (
                                                        <select
                                                            aria-label={`Stream for ${s.name}`}
                                                            className="field !w-28"
                                                            value={row.class_stream_id}
                                                            onChange={(e) => setRow(i, { class_stream_id: e.target.value })}
                                                        >
                                                            <option value="">Stream…</option>
                                                            {targetStreams.map((st) => (
                                                                <option key={st.id} value={st.id}>
                                                                    {st.name}
                                                                </option>
                                                            ))}
                                                        </select>
                                                    )}
                                                    {row.decision === 'graduated' && (
                                                        <span className="py-2 text-xs text-muted-foreground">
                                                            Leaves the school as a graduate
                                                        </span>
                                                    )}
                                                    {row.decision === 'excluded' && (
                                                        <span className="py-2 text-xs text-muted-foreground">Stays as they are</span>
                                                    )}
                                                </div>
                                            </td>
                                            <td>
                                                <input
                                                    aria-label={`Reason for ${s.name}`}
                                                    className="field min-w-40"
                                                    maxLength={255}
                                                    value={row.reason}
                                                    onChange={(e) => setRow(i, { reason: e.target.value })}
                                                />
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <div className="space-y-3 border-t p-4">
                        <TextareaField
                            id="notes"
                            label="Notes"
                            optional
                            rows={2}
                            maxLength={500}
                            value={form.data.notes}
                            onChange={(v) => form.setData('notes', v)}
                            error={form.errors.notes}
                        />
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <p className="text-sm">{decisions.map((d) => `${d.label}: ${counts[d.value] ?? 0}`).join(' · ')}</p>
                            <div className="flex gap-2">
                                <Button variant="outline" asChild>
                                    <Link href="/school/promotions">Cancel</Link>
                                </Button>
                                <Dialog open={confirming} onOpenChange={setConfirming}>
                                    <DialogTrigger asChild>
                                        <Button disabled={rows.every((r) => r.decision === 'excluded')}>Review and confirm</Button>
                                    </DialogTrigger>
                                    <DialogContent>
                                        <DialogHeader>
                                            <DialogTitle>Apply these decisions?</DialogTitle>
                                            <DialogDescription>
                                                {counts.promoted ?? 0} promoted, {counts.repeated ?? 0} repeating, {counts.graduated ?? 0}{' '}
                                                graduated and {counts.excluded ?? 0} left out. Their {from.name} enrolments are completed
                                                and new {to.name} enrolments created. If any decision fails, nothing is changed.
                                            </DialogDescription>
                                        </DialogHeader>
                                        <DialogFooter>
                                            <DialogClose asChild>
                                                <Button variant="outline">Cancel</Button>
                                            </DialogClose>
                                            <Button onClick={submit} disabled={form.processing}>
                                                {form.processing ? 'Applying…' : 'Apply decisions'}
                                            </Button>
                                        </DialogFooter>
                                    </DialogContent>
                                </Dialog>
                            </div>
                        </div>
                    </div>
                </section>
            )}
        </>
    );
}
