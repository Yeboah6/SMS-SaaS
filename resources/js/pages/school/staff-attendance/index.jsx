import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

import { PageErrors } from '@/components/academics/page-errors';
import { StatusPicker } from '@/components/academics/status-picker';
import { SelectField, TextField } from '@/components/forms/fields';
import { FormDialog } from '@/components/people/form-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { formatDate, titleCase } from '@/utils/format';

function CorrectDialog({ person, statuses }) {
    const entry = person.entry;
    const form = useForm({
        status: entry.status,
        arrived_at: entry.arrivedAt ?? '',
        departed_at: entry.departedAt ?? '',
        remarks: entry.remarks ?? '',
        reason: '',
    });

    return (
        <FormDialog
            trigger={
                <Button size="sm" variant="outline">
                    Correct
                </Button>
            }
            title={`Correct ${person.name}`}
            description="The change is recorded with your name, the time and the reason."
            submitLabel="Save correction"
            processing={form.processing}
            onSubmit={(close) => form.put(`/school/staff-attendance/${entry.id}`, { preserveScroll: true, onSuccess: close })}
        >
            <SelectField
                id={`status-${entry.id}`}
                label="Status"
                options={statuses}
                value={form.data.status}
                onChange={(v) => form.setData('status', v)}
                error={form.errors.status}
            />
            <div className="grid gap-3 sm:grid-cols-2">
                <TextField
                    id={`arrived-${entry.id}`}
                    label="Arrived"
                    type="time"
                    optional
                    value={form.data.arrived_at}
                    onChange={(v) => form.setData('arrived_at', v)}
                    error={form.errors.arrived_at}
                />
                <TextField
                    id={`departed-${entry.id}`}
                    label="Left"
                    type="time"
                    optional
                    value={form.data.departed_at}
                    onChange={(v) => form.setData('departed_at', v)}
                    error={form.errors.departed_at}
                />
            </div>
            <TextField
                id={`remarks-${entry.id}`}
                label="Remark"
                optional
                maxLength={255}
                value={form.data.remarks}
                onChange={(v) => form.setData('remarks', v)}
                error={form.errors.remarks}
            />
            <TextField
                id={`reason-${entry.id}`}
                label="Reason"
                required
                maxLength={500}
                value={form.data.reason}
                onChange={(v) => form.setData('reason', v)}
                error={form.errors.reason}
            />
        </FormDialog>
    );
}

export default function StaffAttendance({ date, dateLabel, isFuture, range, staff, corrections, statuses, can }) {
    const pending = staff.filter((p) => !p.entry);
    const form = useForm({ date, entries: {} });
    const [day, setDay] = useState(date);
    const entries = form.data.entries;
    const marked = Object.values(entries).filter((e) => e.status).length;
    const setEntry = (id, patch) => form.setData('entries', { ...entries, [id]: { ...(entries[id] ?? {}), ...patch } });

    const submit = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            date: data.date,
            entries: Object.fromEntries(Object.entries(data.entries).filter(([, v]) => v.status)),
        })).post('/school/staff-attendance', {
            preserveScroll: true,
            onSuccess: () => form.setData('entries', {}),
        });
    };

    return (
        <>
            <Head title="Staff attendance" />
            <PageHeader
                title="Staff attendance"
                description="The daily staff register. This is attendance only; whether someone is employed, on leave or suspended is their employment status on the staff record."
                breadcrumbs={[{ title: 'Attendance' }, { title: 'Staff attendance' }]}
                actions={
                    <input
                        type="date"
                        aria-label="Day"
                        className="field !w-auto"
                        value={day}
                        onChange={(e) => {
                            setDay(e.target.value);
                            router.get('/school/staff-attendance', { date: e.target.value }, { preserveScroll: true });
                        }}
                    />
                }
            />
            <PageErrors except={['entries']} />
            <form onSubmit={submit}>
                <section className="panel !p-0">
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b p-4">
                        <div>
                            <h2 className="panel-title">{dateLabel}</h2>
                            <p className="text-xs text-muted-foreground">
                                {staff.length - pending.length} of {staff.length} recorded. Rates are for {formatDate(range.from)} –{' '}
                                {formatDate(range.to)}.
                            </p>
                        </div>
                        {can.record && pending.length > 0 && !isFuture && (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    form.setData(
                                        'entries',
                                        Object.fromEntries(
                                            pending.map((p) => [p.id, { ...(entries[p.id] ?? {}), status: statuses[0]?.value }]),
                                        ),
                                    )
                                }
                            >
                                Mark everyone not recorded {statuses[0]?.label.toLowerCase()}
                            </Button>
                        )}
                    </div>
                    {staff.length === 0 ? (
                        <EmptyState
                            title="No staff on the register"
                            description="Staff who are employed (active, on leave or suspended) on the day are listed."
                        />
                    ) : (
                        <div className="table-wrap">
                            <table className="data-table">
                                <thead>
                                    <tr>
                                        <th>Name</th>
                                        <th>Status</th>
                                        <th>Arrived</th>
                                        <th>Left</th>
                                        <th>Remark</th>
                                        <th>Rate</th>
                                        <th />
                                    </tr>
                                </thead>
                                <tbody>
                                    {staff.map((p) => (
                                        <tr key={p.id}>
                                            <td className="whitespace-nowrap">
                                                <span className="font-medium">{p.name}</span>
                                                <span className="block text-xs text-muted-foreground">
                                                    {p.staffNumber} · {titleCase(p.category)}
                                                    {p.employmentStatus !== 'active' && ` · ${titleCase(p.employmentStatus)}`}
                                                </span>
                                                {form.errors[`entries.${p.id}.status`] && (
                                                    <span className="block text-xs text-destructive">
                                                        {form.errors[`entries.${p.id}.status`]}
                                                    </span>
                                                )}
                                            </td>
                                            {p.entry ? (
                                                <>
                                                    <td>
                                                        <StatusBadge value={p.entry.status} />
                                                        {p.entry.recordedBy && (
                                                            <span className="block text-xs text-muted-foreground">
                                                                by {p.entry.recordedBy}
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td>{p.entry.arrivedAt ?? '—'}</td>
                                                    <td>{p.entry.departedAt ?? '—'}</td>
                                                    <td>{p.entry.remarks ?? ''}</td>
                                                </>
                                            ) : (
                                                <>
                                                    <td>
                                                        <StatusPicker
                                                            name={`Status of ${p.name}`}
                                                            statuses={statuses}
                                                            value={entries[p.id]?.status}
                                                            disabled={!can.record || isFuture}
                                                            onChange={(status) => setEntry(p.id, { status })}
                                                        />
                                                    </td>
                                                    <td>
                                                        <input
                                                            type="time"
                                                            aria-label={`${p.name} arrived`}
                                                            className="field !w-28"
                                                            disabled={!can.record || isFuture}
                                                            value={entries[p.id]?.arrived_at ?? ''}
                                                            onChange={(e) => setEntry(p.id, { arrived_at: e.target.value })}
                                                        />
                                                    </td>
                                                    <td>
                                                        <input
                                                            type="time"
                                                            aria-label={`${p.name} left`}
                                                            className="field !w-28"
                                                            disabled={!can.record || isFuture}
                                                            value={entries[p.id]?.departed_at ?? ''}
                                                            onChange={(e) => setEntry(p.id, { departed_at: e.target.value })}
                                                        />
                                                    </td>
                                                    <td>
                                                        <input
                                                            aria-label={`Remark for ${p.name}`}
                                                            className="field min-w-32"
                                                            maxLength={255}
                                                            disabled={!can.record || isFuture}
                                                            value={entries[p.id]?.remarks ?? ''}
                                                            onChange={(e) => setEntry(p.id, { remarks: e.target.value })}
                                                        />
                                                    </td>
                                                </>
                                            )}
                                            <td className="whitespace-nowrap">
                                                {p.rate?.rate === null || p.rate === null ? '—' : `${p.rate.rate}% (${p.rate.total})`}
                                            </td>
                                            <td className="text-right">
                                                {p.entry && can.correct && <CorrectDialog person={p} statuses={statuses} />}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    {can.record && pending.length > 0 && (
                        <div className="flex items-center justify-between gap-3 border-t p-4">
                            <p className="text-xs text-muted-foreground">
                                {isFuture
                                    ? 'Attendance cannot be recorded for a future date.'
                                    : `${marked} marked. Unmarked staff are left for later.`}
                            </p>
                            <Button type="submit" disabled={form.processing || marked === 0 || isFuture}>
                                {form.processing ? 'Saving…' : `Record ${marked} ${marked === 1 ? 'entry' : 'entries'}`}
                            </Button>
                        </div>
                    )}
                </section>
            </form>
            {corrections.length > 0 && (
                <section className="panel mt-5">
                    <h2 className="panel-title">Corrections on this day</h2>
                    <ul className="mt-3 space-y-2 text-sm">
                        {corrections.map((c, i) => (
                            <li key={`${c.at}-${i}`}>
                                <strong>{c.name}</strong>: <StatusBadge value={c.from} /> → <StatusBadge value={c.to} /> · {c.reason}{' '}
                                <span className="text-xs text-muted-foreground">
                                    ({c.by ?? 'unknown'}, {formatDate(c.at, true)})
                                </span>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
        </>
    );
}
