import { Head, Link, useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { PageErrors } from '@/components/academics/page-errors';
import { SelectField, TextField, Toggle } from '@/components/forms/fields';
import { FormDialog } from '@/components/people/form-dialog';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';

function PeriodDialog({ period }) {
    const form = useForm({
        name: period?.name ?? '',
        starts_at: period?.startsAt ?? '',
        ends_at: period?.endsAt ?? '',
        is_break: period?.isBreak ?? false,
    });
    const key = period?.id ?? 'new';

    return (
        <FormDialog
            trigger={
                period ? (
                    <Button size="sm" variant="outline">
                        Edit
                    </Button>
                ) : (
                    <Button size="sm">
                        <Plus className="size-4" /> Add period
                    </Button>
                )
            }
            title={period ? `Edit ${period.name}` : 'Add a period or break'}
            description="Periods are ordered by start time and cannot overlap."
            submitLabel={period ? 'Save' : 'Add'}
            processing={form.processing}
            onSubmit={(close) =>
                period
                    ? form.put(`/school/timetable/periods/${period.id}`, { preserveScroll: true, onSuccess: close })
                    : form.post('/school/timetable/periods', {
                          preserveScroll: true,
                          onSuccess: () => {
                              form.reset();
                              close();
                          },
                      })
            }
        >
            <TextField
                id={`period-name-${key}`}
                label="Name"
                required
                maxLength={50}
                placeholder="Period 1"
                value={form.data.name}
                onChange={(v) => form.setData('name', v)}
                error={form.errors.name}
            />
            <div className="grid gap-3 sm:grid-cols-2">
                <TextField
                    id={`period-start-${key}`}
                    label="Starts"
                    type="time"
                    required
                    value={form.data.starts_at}
                    onChange={(v) => form.setData('starts_at', v)}
                    error={form.errors.starts_at}
                />
                <TextField
                    id={`period-end-${key}`}
                    label="Ends"
                    type="time"
                    required
                    value={form.data.ends_at}
                    onChange={(v) => form.setData('ends_at', v)}
                    error={form.errors.ends_at}
                />
            </div>
            <Toggle
                id={`period-break-${key}`}
                label="This is a break"
                description="No lessons can be scheduled in a break."
                checked={form.data.is_break}
                onChange={(v) => form.setData('is_break', v)}
                error={form.errors.is_break}
            />
        </FormDialog>
    );
}

function RoomDialog({ room }) {
    const form = useForm({
        name: room?.name ?? '',
        code: room?.code ?? '',
        capacity: room?.capacity ?? '',
        status: room?.status ?? 'active',
    });
    const key = room?.id ?? 'new';

    return (
        <FormDialog
            trigger={
                room ? (
                    <Button size="sm" variant="outline">
                        Edit
                    </Button>
                ) : (
                    <Button size="sm">
                        <Plus className="size-4" /> Add room
                    </Button>
                )
            }
            title={room ? `Edit ${room.name}` : 'Add a room'}
            submitLabel={room ? 'Save' : 'Add'}
            processing={form.processing}
            onSubmit={(close) =>
                room
                    ? form.put(`/school/timetable/rooms/${room.id}`, { preserveScroll: true, onSuccess: close })
                    : form.post('/school/timetable/rooms', {
                          preserveScroll: true,
                          onSuccess: () => {
                              form.reset();
                              close();
                          },
                      })
            }
        >
            <TextField
                id={`room-name-${key}`}
                label="Name"
                required
                maxLength={60}
                placeholder="Science lab"
                value={form.data.name}
                onChange={(v) => form.setData('name', v)}
                error={form.errors.name}
            />
            <div className="grid gap-3 sm:grid-cols-2">
                <TextField
                    id={`room-code-${key}`}
                    label="Code"
                    optional
                    maxLength={20}
                    value={form.data.code}
                    onChange={(v) => form.setData('code', v)}
                    error={form.errors.code}
                />
                <TextField
                    id={`room-capacity-${key}`}
                    label="Capacity"
                    optional
                    type="number"
                    min={1}
                    value={form.data.capacity}
                    onChange={(v) => form.setData('capacity', v)}
                    error={form.errors.capacity}
                />
            </div>
            {room && (
                <SelectField
                    id={`room-status-${key}`}
                    label="Status"
                    options={[
                        { value: 'active', label: 'Active' },
                        { value: 'inactive', label: 'Inactive' },
                    ]}
                    value={form.data.status}
                    onChange={(v) => form.setData('status', v)}
                    error={form.errors.status}
                />
            )}
        </FormDialog>
    );
}

export default function TimetableSetup({ periods, rooms }) {
    const action = useAction();
    const remove = (url, title, description) => (
        <ConfirmDialog
            trigger={
                <Button size="sm" variant="outline">
                    Remove
                </Button>
            }
            title={title}
            description={description}
            confirmLabel="Remove"
            destructive
            processing={action.processing}
            error={action.error}
            onConfirm={(_, close) => action.run(url, {}, close, 'delete')}
        />
    );

    return (
        <>
            <Head title="Periods and rooms" />
            <PageHeader
                title="Periods and rooms"
                description="The school day's periods and breaks, and the rooms lessons can use. School days come from Settings → Attendance."
                breadcrumbs={[{ title: 'Timetable', href: '/school/timetable' }, { title: 'Periods and rooms' }]}
                actions={
                    <Button variant="outline" asChild>
                        <Link href="/school/timetable">Back to timetable</Link>
                    </Button>
                }
            />
            <PageErrors except={['name', 'starts_at', 'ends_at', 'is_break', 'code', 'capacity', 'status']} />
            <div className="grid gap-5 xl:grid-cols-2">
                <section className="panel !p-0">
                    <div className="flex items-center justify-between border-b p-4">
                        <h2 className="panel-title">Periods</h2>
                        <PeriodDialog />
                    </div>
                    {periods.length === 0 ? (
                        <EmptyState title="No periods" description="Add the periods and breaks of a school day." />
                    ) : (
                        <div className="table-wrap">
                            <table className="data-table">
                                <thead>
                                    <tr>
                                        <th>Name</th>
                                        <th>Time</th>
                                        <th>Lessons</th>
                                        <th className="text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {periods.map((p) => (
                                        <tr key={p.id}>
                                            <td className="font-medium">
                                                {p.name}
                                                {p.isBreak && <span className="ml-2 text-xs text-muted-foreground">Break</span>}
                                            </td>
                                            <td className="whitespace-nowrap">
                                                {p.startsAt}–{p.endsAt}
                                            </td>
                                            <td>{p.isBreak ? '—' : p.lessons}</td>
                                            <td className="text-right whitespace-nowrap">
                                                <div className="inline-flex gap-2">
                                                    <PeriodDialog period={p} />
                                                    {p.lessons === 0 &&
                                                        remove(
                                                            `/school/timetable/periods/${p.id}`,
                                                            `Remove ${p.name}?`,
                                                            'No lessons use this period.',
                                                        )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
                <section className="panel !p-0">
                    <div className="flex items-center justify-between border-b p-4">
                        <h2 className="panel-title">Rooms</h2>
                        <RoomDialog />
                    </div>
                    {rooms.length === 0 ? (
                        <EmptyState
                            title="No rooms"
                            description="Rooms are optional. Add them to schedule lessons in specific rooms and avoid double booking."
                        />
                    ) : (
                        <div className="table-wrap">
                            <table className="data-table">
                                <thead>
                                    <tr>
                                        <th>Room</th>
                                        <th>Capacity</th>
                                        <th>Lessons</th>
                                        <th>Status</th>
                                        <th className="text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rooms.map((r) => (
                                        <tr key={r.id}>
                                            <td className="font-medium">
                                                {r.name}
                                                {r.code && <span className="ml-2 font-mono text-xs text-muted-foreground">{r.code}</span>}
                                            </td>
                                            <td>{r.capacity ?? '—'}</td>
                                            <td>{r.lessons}</td>
                                            <td>
                                                <StatusBadge value={r.status} />
                                            </td>
                                            <td className="text-right whitespace-nowrap">
                                                <div className="inline-flex gap-2">
                                                    <RoomDialog room={r} />
                                                    {r.lessons === 0 &&
                                                        remove(
                                                            `/school/timetable/rooms/${r.id}`,
                                                            `Remove ${r.name}?`,
                                                            'No lessons use this room.',
                                                        )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>
        </>
    );
}
