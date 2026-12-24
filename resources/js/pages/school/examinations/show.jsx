import { Head, Link, useForm } from '@inertiajs/react';
import { CalendarPlus, ListPlus } from 'lucide-react';

import { ClassStreamFields } from '@/components/academics/class-stream-fields';
import { PageErrors } from '@/components/academics/page-errors';
import { SelectField, TextField } from '@/components/forms/fields';
import { FormDialog } from '@/components/people/form-dialog';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { ProgressBar } from '@/components/shared/progress-bar';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';
import { formatDate } from '@/utils/format';

function PaperDialog({ examination, options, paper }) {
    const form = useForm({
        school_class_id: paper?.classId ?? '',
        class_stream_id: paper?.streamId ?? '',
        subject_id: paper?.subjectId ?? '',
        paper_date: paper?.date ?? '',
        starts_at: paper?.startsAt ?? '',
        ends_at: paper?.endsAt ?? '',
        venue: paper?.venue ?? '',
        marks_teacher_id: paper?.marksTeacherId ?? '',
    });
    const subjects = options.classSubjects[form.data.school_class_id] ?? [];
    const key = paper?.id ?? 'new';

    return (
        <FormDialog
            trigger={
                paper ? (
                    <Button size="sm" variant="outline">
                        Edit
                    </Button>
                ) : (
                    <Button variant="outline">
                        <CalendarPlus className="size-4" /> Add paper
                    </Button>
                )
            }
            title={paper ? `Edit ${paper.class}${paper.stream ? ` ${paper.stream}` : ''} · ${paper.subject}` : 'Schedule a paper'}
            description="Date and time are optional; the same class cannot sit two papers at the same time."
            submitLabel={paper ? 'Save paper' : 'Add paper'}
            processing={form.processing}
            onSubmit={(close) => {
                const options = {
                    preserveScroll: true,
                    onSuccess: () => {
                        if (!paper) form.reset();
                        close();
                    },
                };
                paper
                    ? form.put(`/school/examinations/${examination.id}/papers/${paper.id}`, options)
                    : form.post(`/school/examinations/${examination.id}/papers`, options);
            }}
        >
            <div className="grid gap-3 sm:grid-cols-2">
                <ClassStreamFields
                    classes={options.classes}
                    classId={form.data.school_class_id}
                    streamId={form.data.class_stream_id}
                    onChange={(patch) =>
                        form.setData({ ...form.data, ...patch, ...(patch.school_class_id !== undefined ? { subject_id: '' } : {}) })
                    }
                    errors={form.errors}
                />
            </div>
            <SelectField
                id={`subject-${key}`}
                label="Subject"
                placeholder="Choose a subject"
                options={subjects}
                value={form.data.subject_id}
                onChange={(v) => form.setData('subject_id', v)}
                error={form.errors.subject_id}
            />
            <div className="grid gap-3 sm:grid-cols-3">
                <TextField
                    id={`date-${key}`}
                    label="Date"
                    type="date"
                    optional
                    value={form.data.paper_date}
                    onChange={(v) => form.setData('paper_date', v)}
                    error={form.errors.paper_date}
                />
                <TextField
                    id={`starts-${key}`}
                    label="Starts"
                    type="time"
                    optional
                    value={form.data.starts_at}
                    onChange={(v) => form.setData('starts_at', v)}
                    error={form.errors.starts_at}
                />
                <TextField
                    id={`ends-${key}`}
                    label="Ends"
                    type="time"
                    optional
                    value={form.data.ends_at}
                    onChange={(v) => form.setData('ends_at', v)}
                    error={form.errors.ends_at}
                />
            </div>
            <TextField
                id={`venue-${key}`}
                label="Venue"
                optional
                maxLength={60}
                value={form.data.venue}
                onChange={(v) => form.setData('venue', v)}
                error={form.errors.venue}
            />
            <SelectField
                id={`marks-teacher-${key}`}
                label="Marks entered by"
                optional
                placeholder="The class's teachers of the subject"
                options={options.teachers}
                value={form.data.marks_teacher_id}
                onChange={(v) => form.setData('marks_teacher_id', v)}
                error={form.errors.marks_teacher_id}
            />
        </FormDialog>
    );
}

function GenerateDialog({ examination, options }) {
    const form = useForm({ school_class_id: '', class_stream_id: '' });

    return (
        <FormDialog
            trigger={
                <Button variant="outline">
                    <ListPlus className="size-4" /> Add all subjects of a class
                </Button>
            }
            title="Add every subject of a class"
            description="One paper per subject of the class that is not scheduled yet. When exactly one teacher teaches a subject in the class, they enter its marks."
            submitLabel="Add papers"
            processing={form.processing}
            onSubmit={(close) =>
                form.post(`/school/examinations/${examination.id}/papers/generate`, { preserveScroll: true, onSuccess: close })
            }
        >
            <ClassStreamFields
                classes={options.classes}
                classId={form.data.school_class_id}
                streamId={form.data.class_stream_id}
                onChange={(patch) => form.setData({ ...form.data, ...patch })}
                errors={form.errors}
            />
        </FormDialog>
    );
}

export default function ExaminationShow({ examination, papers, hiddenPapers, options, can }) {
    const action = useAction();
    const editable = can.manage && examination.status !== 'published';
    const totals = papers.reduce((t, p) => ({ expected: t.expected + p.progress.expected, entered: t.entered + p.progress.entered }), {
        expected: 0,
        entered: 0,
    });
    const submitted = papers.filter((p) => p.marksStatus === 'submitted').length;

    return (
        <>
            <Head title={examination.name} />
            <PageHeader
                title={examination.name}
                description={`${examination.type} · ${examination.term} ${examination.year} · ${formatDate(examination.startsOn)} – ${formatDate(examination.endsOn)}`}
                breadcrumbs={[{ title: 'Examinations', href: '/school/examinations' }, { title: examination.name }]}
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        <StatusBadge value={examination.status} />
                        {editable && (
                            <Button variant="outline" asChild>
                                <Link href={`/school/examinations/${examination.id}/edit`}>Edit</Link>
                            </Button>
                        )}
                        {(can.viewResults || can.preview) && examination.status !== 'draft' && (
                            <Button variant="outline" asChild>
                                <Link href={`/school/examinations/${examination.id}/results`}>Results</Link>
                            </Button>
                        )}
                        {examination.publication && (
                            <Button variant="outline" asChild>
                                <Link href={`/school/examinations/${examination.id}/report-cards`}>Report cards</Link>
                            </Button>
                        )}
                        {can.manage && examination.status === 'draft' && (
                            <>
                                <ConfirmDialog
                                    trigger={<Button>Open marks entry</Button>}
                                    title="Open marks entry?"
                                    description="Teachers can then enter marks for their papers. The type, term, grading system and components are locked while marks entry is open."
                                    confirmLabel="Open marks entry"
                                    processing={action.processing}
                                    error={action.error}
                                    onConfirm={(_, close) => action.run(`/school/examinations/${examination.id}/open`, {}, close)}
                                />
                                <ConfirmDialog
                                    trigger={<Button variant="outline">Delete</Button>}
                                    title={`Delete ${examination.name}?`}
                                    description="Only a draft examination without marks can be deleted."
                                    confirmLabel="Delete"
                                    destructive
                                    processing={action.processing}
                                    error={action.error}
                                    onConfirm={(_, close) => action.run(`/school/examinations/${examination.id}`, {}, close, 'delete')}
                                />
                            </>
                        )}
                        {can.manage && examination.status === 'open' && totals.entered === 0 && (
                            <ConfirmDialog
                                trigger={<Button variant="outline">Back to draft</Button>}
                                title="Return to draft?"
                                description="Marks entry closes so the set-up can change. Only possible while no marks have been entered."
                                confirmLabel="Return to draft"
                                processing={action.processing}
                                error={action.error}
                                onConfirm={(_, close) => action.run(`/school/examinations/${examination.id}/draft`, {}, close)}
                            />
                        )}
                    </div>
                }
            />
            <PageErrors
                except={[
                    'school_class_id',
                    'class_stream_id',
                    'subject_id',
                    'paper_date',
                    'starts_at',
                    'ends_at',
                    'venue',
                    'marks_teacher_id',
                ]}
            />
            <div className="mb-5 grid gap-5 lg:grid-cols-[1fr_1fr]">
                <section className="panel">
                    <h2 className="panel-title">Set-up</h2>
                    <dl className="mt-3 grid grid-cols-2 gap-3 text-sm">
                        <div>
                            <dt className="text-xs text-muted-foreground">Grading system</dt>
                            <dd className="font-medium">{examination.gradingSystem}</dd>
                        </div>
                        <div>
                            <dt className="text-xs text-muted-foreground">Created by</dt>
                            <dd className="font-medium">{examination.createdBy ?? '—'}</dd>
                        </div>
                    </dl>
                    {examination.description && <p className="mt-3 text-sm text-muted-foreground">{examination.description}</p>}
                    <table className="data-table mt-3">
                        <thead>
                            <tr>
                                <th>Component</th>
                                <th>Out of</th>
                                <th>Weight</th>
                            </tr>
                        </thead>
                        <tbody>
                            {examination.components.map((c) => (
                                <tr key={c.name}>
                                    <td>{c.name}</td>
                                    <td>{Number(c.maxScore)}</td>
                                    <td>{Number(c.weight)}%</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </section>
                <section className="panel">
                    <h2 className="panel-title">Progress</h2>
                    <div className="mt-3 space-y-3 text-sm">
                        <div>
                            <div className="mb-1 flex justify-between text-xs">
                                <span>Marks entered</span>
                                <span>
                                    {totals.entered} / {totals.expected}
                                </span>
                            </div>
                            <ProgressBar value={totals.expected ? (totals.entered * 100) / totals.expected : 0} label="Marks entered" />
                        </div>
                        <div>
                            <div className="mb-1 flex justify-between text-xs">
                                <span>Papers submitted</span>
                                <span>
                                    {submitted} / {papers.length}
                                </span>
                            </div>
                            <ProgressBar value={papers.length ? (submitted * 100) / papers.length : 0} label="Papers submitted" />
                        </div>
                        {examination.publication ? (
                            <p className="rounded-xl bg-success-soft p-3 text-xs">
                                Results published (version {examination.publication.version}) on{' '}
                                {formatDate(examination.publication.publishedAt, true)}
                                {examination.publication.incomplete && ` – incomplete: ${examination.publication.overrideReason}`}
                            </p>
                        ) : (
                            <p className="text-xs text-muted-foreground">
                                Results are not published. Unpublished results are never shown to teachers, students or parents.
                            </p>
                        )}
                    </div>
                </section>
            </div>
            <section className="panel !p-0">
                <div className="flex flex-wrap items-center justify-between gap-2 border-b p-4">
                    <div>
                        <h2 className="panel-title">Papers</h2>
                        {hiddenPapers > 0 && (
                            <p className="text-xs text-muted-foreground">
                                {hiddenPapers} other papers belong to classes or subjects you do not teach.
                            </p>
                        )}
                    </div>
                    {editable && options && (
                        <div className="flex flex-wrap gap-2">
                            <GenerateDialog examination={examination} options={options} />
                            <PaperDialog examination={examination} options={options} />
                        </div>
                    )}
                </div>
                {papers.length === 0 ? (
                    <EmptyState
                        title="No papers"
                        description={
                            can.manage
                                ? 'Schedule a paper for each class and subject that sits this examination.'
                                : 'You have no papers in this examination.'
                        }
                    />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th>Class</th>
                                    <th>Subject</th>
                                    <th>When</th>
                                    <th>Marks by</th>
                                    <th className="w-40">Marks</th>
                                    <th>Status</th>
                                    <th className="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {papers.map((p) => (
                                    <tr key={p.id}>
                                        <td className="whitespace-nowrap">
                                            {p.class}
                                            {p.stream ? ` ${p.stream}` : ''}
                                        </td>
                                        <td>{p.subject}</td>
                                        <td className="whitespace-nowrap text-xs">
                                            {p.date ? formatDate(p.date) : '—'}
                                            {p.startsAt && ` ${p.startsAt}–${p.endsAt}`}
                                            {p.venue && <span className="block text-muted-foreground">{p.venue}</span>}
                                        </td>
                                        <td>{p.marksTeacher ?? <span className="text-xs text-muted-foreground">Subject teachers</span>}</td>
                                        <td>
                                            <ProgressBar
                                                value={p.progress.expected ? (p.progress.entered * 100) / p.progress.expected : 0}
                                                label="Marks entered"
                                            />
                                            <span className="text-xs text-muted-foreground">
                                                {p.progress.entered} / {p.progress.expected}
                                            </span>
                                        </td>
                                        <td>
                                            <StatusBadge value={p.marksStatus} />
                                        </td>
                                        <td className="text-right whitespace-nowrap">
                                            <div className="inline-flex gap-2">
                                                {examination.status !== 'draft' && (
                                                    <Button
                                                        size="sm"
                                                        asChild
                                                        variant={
                                                            p.canEnter && examination.status === 'open' && p.marksStatus !== 'submitted'
                                                                ? 'default'
                                                                : 'outline'
                                                        }
                                                    >
                                                        <Link href={`/school/examinations/${examination.id}/papers/${p.id}/marks`}>
                                                            {p.canEnter && examination.status === 'open' && p.marksStatus !== 'submitted'
                                                                ? 'Enter marks'
                                                                : 'Marks'}
                                                        </Link>
                                                    </Button>
                                                )}
                                                {editable && options && (
                                                    <PaperDialog examination={examination} options={options} paper={p} />
                                                )}
                                                {editable && p.progress.entered === 0 && (
                                                    <ConfirmDialog
                                                        trigger={
                                                            <Button size="sm" variant="outline">
                                                                Remove
                                                            </Button>
                                                        }
                                                        title="Remove this paper?"
                                                        description={`${p.class}${p.stream ? ` ${p.stream}` : ''} · ${p.subject}. Papers with marks cannot be removed.`}
                                                        confirmLabel="Remove"
                                                        destructive
                                                        processing={action.processing}
                                                        error={action.error}
                                                        onConfirm={(_, close) =>
                                                            action.run(
                                                                `/school/examinations/${examination.id}/papers/${p.id}`,
                                                                {},
                                                                close,
                                                                'delete',
                                                            )
                                                        }
                                                    />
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
        </>
    );
}
