import { Head, Link, useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useMemo } from 'react';

import { ClassStreamFields } from '@/components/academics/class-stream-fields';
import { PageErrors } from '@/components/academics/page-errors';
import { SelectField, TextField } from '@/components/forms/fields';
import { FormDialog } from '@/components/people/form-dialog';
import { Can } from '@/components/shared/can';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { FilterSelect } from '@/components/shared/filter-select';
import { PageHeader } from '@/components/shared/page-header';
import { Pagination } from '@/components/shared/pagination';
import { Segmented } from '@/components/shared/segmented';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';
import { useFilters } from '@/hooks/use-filters';
import { formatDate } from '@/utils/format';

const VIEWS = { 'By teacher': 'teacher', 'By class': 'class', 'By subject': 'subject' };

function AssignDialog({ options }) {
    const form = useForm({ staff_member_id: '', school_class_id: '', class_stream_id: '', subject_id: '' });
    const subjects = options.classSubjects[form.data.school_class_id] ?? [];

    return (
        <FormDialog
            trigger={
                <Button>
                    <Plus className="size-4" /> Assign teacher
                </Button>
            }
            title="Assign a teacher"
            description="Leave the subject blank to make the teacher the class (or stream) teacher of all its subjects."
            submitLabel="Assign"
            processing={form.processing}
            onSubmit={(close) =>
                form.post('/school/teaching-assignments', {
                    preserveScroll: true,
                    onSuccess: () => {
                        form.reset();
                        close();
                    },
                })
            }
        >
            <SelectField
                id="staff_member_id"
                label="Teacher"
                placeholder="Choose a teacher"
                options={options.teachers}
                value={form.data.staff_member_id}
                onChange={(v) => form.setData('staff_member_id', v)}
                error={form.errors.staff_member_id}
            />
            <ClassStreamFields
                classes={options.classes}
                classId={form.data.school_class_id}
                streamId={form.data.class_stream_id}
                onChange={(patch) =>
                    form.setData({ ...form.data, ...patch, ...(patch.school_class_id !== undefined ? { subject_id: '' } : {}) })
                }
                errors={form.errors}
            />
            <SelectField
                id="subject_id"
                label="Subject"
                optional
                placeholder="All subjects (class teacher)"
                options={subjects}
                value={form.data.subject_id}
                onChange={(v) => form.setData('subject_id', v)}
                error={form.errors.subject_id ?? form.errors.assignment}
                hint={
                    form.data.school_class_id && subjects.length === 0
                        ? 'This class has no subjects yet. Add them on the class page.'
                        : undefined
                }
            />
        </FormDialog>
    );
}

function ReassignDialog({ assignment, teachers }) {
    const form = useForm({ staff_member_id: '', reason: '' });

    return (
        <FormDialog
            trigger={
                <Button size="sm" variant="outline">
                    Reassign
                </Button>
            }
            title="Reassign"
            description={`${assignment.class}${assignment.stream ? ` ${assignment.stream}` : ''} · ${assignment.subject ?? 'all subjects'}. The current assignment ends today and stays in the history.`}
            submitLabel="Reassign"
            processing={form.processing}
            onSubmit={(close) =>
                form.post(`/school/teaching-assignments/${assignment.id}/reassign`, { preserveScroll: true, onSuccess: close })
            }
        >
            <SelectField
                id={`reassign-${assignment.id}`}
                label="New teacher"
                placeholder="Choose a teacher"
                options={teachers.filter((t) => t.value !== assignment.teacherId)}
                value={form.data.staff_member_id}
                onChange={(v) => form.setData('staff_member_id', v)}
                error={form.errors.staff_member_id ?? form.errors.assignment}
            />
            <TextField
                id={`reassign-reason-${assignment.id}`}
                label="Reason"
                optional
                maxLength={255}
                value={form.data.reason}
                onChange={(v) => form.setData('reason', v)}
                error={form.errors.reason}
            />
        </FormDialog>
    );
}

export default function TeachingAssignments({ assignments, filters, options }) {
    const f = useFilters('/school/teaching-assignments', filters);
    const action = useAction();
    const open = f.values.status !== 'ended';
    const rows = assignments.data;

    // Group the rows by the chosen view so each teacher, class or subject reads as one block.
    const groups = useMemo(() => {
        const key =
            {
                teacher: (a) => a.teacher,
                class: (a) => a.class + (a.stream ? ` ${a.stream}` : ''),
                subject: (a) => a.subject ?? 'Class teacher (all subjects)',
            }[f.values.view] ?? ((a) => a.teacher);
        const map = new Map();
        rows.forEach((a) => map.set(key(a), [...(map.get(key(a)) ?? []), a]));

        return [...map.entries()].sort(([a], [b]) => String(a).localeCompare(String(b)));
    }, [rows, f.values.view]);

    return (
        <>
            <Head title="Teaching assignments" />
            <PageHeader
                title="Teaching assignments"
                description="Who teaches which subject in which class. Reassigning or ending keeps the old assignment in the history; teachers' identities are never changed here."
                breadcrumbs={[{ title: 'Academics' }, { title: 'Teaching assignments' }]}
                actions={
                    <Can permission="teaching_assignments.manage">
                        <AssignDialog options={options} />
                    </Can>
                }
            />
            <PageErrors except={['staff_member_id', 'school_class_id', 'class_stream_id', 'subject_id']} />
            <section className="panel !p-0">
                <div className="flex flex-wrap items-center gap-2 border-b p-4">
                    <Segmented
                        label="Group by"
                        options={Object.keys(VIEWS)}
                        value={Object.keys(VIEWS).find((k) => VIEWS[k] === f.values.view) ?? 'By teacher'}
                        onChange={(label) => f.set('view')(VIEWS[label])}
                    />
                    <FilterSelect label="All teachers" value={f.values.teacher} options={options.teachers} onChange={f.set('teacher')} />
                    <FilterSelect label="All classes" value={f.values.class} options={options.classes} onChange={f.set('class')} />
                    <FilterSelect label="All subjects" value={f.values.subject} options={options.subjects} onChange={f.set('subject')} />
                    <FilterSelect
                        label="Current"
                        value={f.values.status === 'ended' ? 'ended' : ''}
                        options={[{ value: 'ended', label: 'History (ended)' }]}
                        onChange={(v) => f.set('status')(v || 'open')}
                    />
                </div>
                {rows.length === 0 ? (
                    <EmptyState
                        title={open ? 'No current assignments' : 'No ended assignments'}
                        description={
                            open
                                ? 'Assign teachers to classes and subjects to build the teaching scope used by attendance, marks and the timetable.'
                                : undefined
                        }
                    />
                ) : (
                    <div className="divide-y">
                        {groups.map(([title, items]) => (
                            <div key={title} className="p-4">
                                <h3 className="mb-2 text-sm font-semibold">
                                    {title} <span className="font-normal text-muted-foreground">· {items.length}</span>
                                </h3>
                                <div className="table-wrap">
                                    <table className="data-table">
                                        <thead>
                                            <tr>
                                                {f.values.view !== 'teacher' && <th>Teacher</th>}
                                                {f.values.view !== 'class' && <th>Class</th>}
                                                {f.values.view !== 'subject' && <th>Subject</th>}
                                                <th>From</th>
                                                {!open && <th>Ended</th>}
                                                {open && <th className="text-right">Actions</th>}
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {items.map((a) => (
                                                <tr key={a.id}>
                                                    {f.values.view !== 'teacher' && (
                                                        <td>
                                                            {a.teacherPublicId ? (
                                                                <Link
                                                                    href={`/school/teachers/${a.teacherPublicId}`}
                                                                    className="font-medium hover:text-primary"
                                                                >
                                                                    {a.teacher}
                                                                </Link>
                                                            ) : (
                                                                a.teacher
                                                            )}
                                                        </td>
                                                    )}
                                                    {f.values.view !== 'class' && (
                                                        <td>
                                                            {a.class}
                                                            {a.stream ? ` ${a.stream}` : ''}
                                                        </td>
                                                    )}
                                                    {f.values.view !== 'subject' && (
                                                        <td>
                                                            {a.subject ?? (
                                                                <span className="text-muted-foreground">All subjects (class teacher)</span>
                                                            )}
                                                        </td>
                                                    )}
                                                    <td className="whitespace-nowrap">{a.startsOn ? formatDate(a.startsOn) : '—'}</td>
                                                    {!open && (
                                                        <td>
                                                            {formatDate(a.endedOn)}
                                                            {a.endReason && (
                                                                <span className="block text-xs text-muted-foreground">{a.endReason}</span>
                                                            )}
                                                        </td>
                                                    )}
                                                    {open && (
                                                        <td className="text-right whitespace-nowrap">
                                                            <Can permission="teaching_assignments.manage">
                                                                <div className="inline-flex gap-2">
                                                                    <ReassignDialog assignment={a} teachers={options.teachers} />
                                                                    <ConfirmDialog
                                                                        trigger={
                                                                            <Button size="sm" variant="outline">
                                                                                End
                                                                            </Button>
                                                                        }
                                                                        title="End this assignment?"
                                                                        description={`${a.teacher} will no longer be assigned to ${a.class}${a.stream ? ` ${a.stream}` : ''} (${a.subject ?? 'all subjects'}). The assignment stays in the history.`}
                                                                        confirmLabel="End assignment"
                                                                        destructive
                                                                        processing={action.processing}
                                                                        error={action.error}
                                                                        onConfirm={(_, close) =>
                                                                            action.run(
                                                                                `/school/teaching-assignments/${a.id}/end`,
                                                                                {},
                                                                                close,
                                                                            )
                                                                        }
                                                                    />
                                                                </div>
                                                            </Can>
                                                        </td>
                                                    )}
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        ))}
                    </div>
                )}
                <Pagination meta={assignments.meta} onPage={f.goToPage} />
            </section>
        </>
    );
}
