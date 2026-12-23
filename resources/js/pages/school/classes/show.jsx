import { Head, Link, router, useForm } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { SelectField, TextField } from '@/components/forms/fields';

import { FormDialog } from '@/components/people/form-dialog';
import { Can } from '@/components/shared/can';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useAuthorization } from '@/hooks/use-authorization';

export default function ClassShow({ schoolClass, options }) {
    const { can } = useAuthorization();
    const base = `/school/classes/${schoolClass.id}`;
    const canUpdate = can('classes.update');

    return (
        <>
            <Head title={schoolClass.name} />
            <PageHeader
                title={schoolClass.name}
                description={`${schoolClass.students} active students${schoolClass.capacity ? ` of ${schoolClass.capacity}` : ''}${schoolClass.classTeacher ? ` · class teacher ${schoolClass.classTeacher}` : ''}`}
                breadcrumbs={[{ title: 'Classes', href: '/school/classes' }, { title: schoolClass.name }]}
                actions={
                    <>
                        <Can permission="students.view">
                            <Button variant="outline" asChild>
                                <Link href={`/school/students?class=${schoolClass.filterId}`}>View students</Link>
                            </Button>
                        </Can>
                        {canUpdate && (
                            <Button variant="outline" asChild>
                                <Link href={`${base}/edit`}>
                                    <Pencil className="size-4" /> Edit
                                </Link>
                            </Button>
                        )}
                        {can('classes.delete') && (
                            <ConfirmDialog
                                trigger={
                                    <Button variant="outline" aria-label="Delete class">
                                        <Trash2 className="size-4" />
                                    </Button>
                                }
                                title="Delete class"
                                description="A class that has ever had students cannot be deleted: make it inactive instead."
                                confirmLabel="Delete"
                                destructive
                                onConfirm={(_, close) => router.delete(base, { onSuccess: close })}
                            />
                        )}
                    </>
                }
            />
            <div className="grid gap-4 lg:grid-cols-2">
                <section className="panel space-y-3">
                    <div className="flex items-center justify-between gap-2">
                        <h2 className="panel-title">Streams</h2>
                        {canUpdate && <StreamDialog base={base} teachers={options.teachers} statuses={options.statuses} />}
                    </div>
                    {schoolClass.streams.length === 0 ? (
                        <p className="text-xs text-muted-foreground">
                            No streams. Add streams (for example A and B) if the class is divided.
                        </p>
                    ) : (
                        <ul className="divide-y text-sm">
                            {schoolClass.streams.map((s) => (
                                <li key={s.id} className="flex items-center justify-between gap-2 py-2">
                                    <div>
                                        <p className="font-medium">
                                            {schoolClass.name} {s.name}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {s.students} students{s.capacity ? ` of ${s.capacity}` : ''}
                                            {s.classTeacher ? ` · ${s.classTeacher}` : ''}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-1">
                                        <StatusBadge value={s.status} />
                                        {canUpdate && (
                                            <>
                                                <StreamDialog
                                                    base={base}
                                                    teachers={options.teachers}
                                                    statuses={options.statuses}
                                                    stream={s}
                                                />
                                                <ConfirmDialog
                                                    trigger={
                                                        <Button size="sm" variant="outline" aria-label={`Delete stream ${s.name}`}>
                                                            <Trash2 className="size-4" />
                                                        </Button>
                                                    }
                                                    title="Delete stream"
                                                    description="A stream that has ever had students cannot be deleted: make it inactive instead."
                                                    confirmLabel="Delete"
                                                    destructive
                                                    onConfirm={(_, close) =>
                                                        router.delete(`${base}/streams/${s.id}`, { preserveScroll: true, onSuccess: close })
                                                    }
                                                />
                                            </>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
                <SubjectsPanel base={base} subjects={schoolClass.subjects} options={options.subjects} canUpdate={canUpdate} />
            </div>
        </>
    );
}

function StreamDialog({ base, teachers, statuses, stream }) {
    const form = useForm({
        name: stream?.name ?? '',
        capacity: stream?.capacity ? String(stream.capacity) : '',
        status: stream?.status ?? 'active',
        class_teacher_id: stream?.classTeacherId ?? '',
    });
    const submit = (close) => {
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                if (!stream) form.reset();
                close();
            },
        };

        if (stream) {
            form.put(`${base}/streams/${stream.id}`, options);
        } else {
            form.post(`${base}/streams`, options);
        }
    };

    return (
        <FormDialog
            trigger={
                stream ? (
                    <Button size="sm" variant="outline" aria-label={`Edit stream ${stream.name}`}>
                        <Pencil className="size-4" />
                    </Button>
                ) : (
                    <Button size="sm">
                        <Plus className="size-4" /> Add stream
                    </Button>
                )
            }
            title={stream ? 'Edit stream' : 'Add stream'}
            submitLabel="Save"
            processing={form.processing}
            onSubmit={submit}
        >
            <TextField
                id="stream-name"
                label="Name"
                required
                maxLength={40}
                placeholder="A"
                value={form.data.name}
                onChange={(v) => form.setData('name', v)}
                error={form.errors.name}
            />
            <TextField
                id="stream-capacity"
                label="Capacity"
                optional
                type="number"
                min={1}
                value={form.data.capacity}
                onChange={(v) => form.setData('capacity', v)}
                error={form.errors.capacity}
            />
            <SelectField
                id="stream-teacher"
                label="Class teacher"
                optional
                placeholder="None"
                options={teachers}
                value={form.data.class_teacher_id}
                onChange={(v) => form.setData('class_teacher_id', v)}
                error={form.errors.class_teacher_id}
            />
            <SelectField
                id="stream-status"
                label="Status"
                options={statuses}
                value={form.data.status}
                onChange={(v) => form.setData('status', v)}
                error={form.errors.status}
            />
        </FormDialog>
    );
}

function SubjectsPanel({ base, subjects, options, canUpdate }) {
    const [editing, setEditing] = useState(false);
    const form = useForm({ subjects: subjects.map((s) => ({ subject_id: s.id, is_compulsory: s.compulsory })) });
    const chosen = new Map(form.data.subjects.map((s) => [s.subject_id, s.is_compulsory]));
    const toggle = (id) =>
        form.setData(
            'subjects',
            chosen.has(id)
                ? form.data.subjects.filter((s) => s.subject_id !== id)
                : [...form.data.subjects, { subject_id: id, is_compulsory: true }],
        );
    const toggleCompulsory = (id) =>
        form.setData(
            'subjects',
            form.data.subjects.map((s) => (s.subject_id === id ? { ...s, is_compulsory: !s.is_compulsory } : s)),
        );

    return (
        <section className="panel space-y-3">
            <div className="flex items-center justify-between gap-2">
                <h2 className="panel-title">Subjects</h2>
                {canUpdate && !editing && (
                    <Button size="sm" variant="outline" onClick={() => setEditing(true)}>
                        <Pencil className="size-4" /> Choose subjects
                    </Button>
                )}
            </div>
            {editing ? (
                <form
                    className="space-y-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.put(`${base}/subjects`, { preserveScroll: true, onSuccess: () => setEditing(false) });
                    }}
                >
                    {options.length === 0 && <p className="text-xs text-muted-foreground">No subjects yet. Create them under Subjects.</p>}
                    <ul className="max-h-80 divide-y overflow-y-auto text-sm">
                        {options.map((o) => (
                            <li key={o.value} className="flex items-center justify-between gap-2 py-1.5">
                                <label className="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        className="accent-[var(--primary)]"
                                        checked={chosen.has(o.value)}
                                        onChange={() => toggle(o.value)}
                                    />
                                    {o.label}
                                </label>
                                {chosen.has(o.value) && (
                                    <label className="flex items-center gap-1 text-xs text-muted-foreground">
                                        <input
                                            type="checkbox"
                                            className="accent-[var(--primary)]"
                                            checked={chosen.get(o.value)}
                                            onChange={() => toggleCompulsory(o.value)}
                                        />
                                        Compulsory
                                    </label>
                                )}
                            </li>
                        ))}
                    </ul>
                    <div className="flex justify-end gap-2">
                        <Button type="button" variant="outline" onClick={() => setEditing(false)}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            Save subjects
                        </Button>
                    </div>
                </form>
            ) : subjects.length === 0 ? (
                <p className="text-xs text-muted-foreground">No subjects linked to this class.</p>
            ) : (
                <ul className="flex flex-wrap gap-2">
                    {subjects.map((s) => (
                        <li key={s.id} className="rounded-full border px-3 py-1 text-xs">
                            {s.name}{' '}
                            <span className="text-muted-foreground">
                                ({s.code}
                                {s.compulsory ? '' : ', elective'})
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
