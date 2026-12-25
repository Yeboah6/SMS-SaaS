import { Head, Link, router, useForm } from '@inertiajs/react';
import { Pencil, Trash2 } from 'lucide-react';
import { useState } from 'react';

import { ActionButton, Money, SimpleTable, StudentCell } from '@/components/finance/shared';
import { StudentPicker } from '@/components/finance/student-picker';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';
import { useAction } from '@/hooks/use-action';
import { formatDate } from '@/utils/format';

function AssignStudents({ structure }) {
    const [chosen, setChosen] = useState([]);
    const form = useForm({ student_ids: [] });

    const add = (student) => {
        if (student && !chosen.some((s) => s.id === student.id)) {
            setChosen([...chosen, student]);
        }
    };

    const submit = (event) => {
        event.preventDefault();
        form.transform(() => ({ student_ids: chosen.map((s) => s.id) }));
        form.post(`/school/finance/fee-structures/${structure.id}/assignments`, { preserveScroll: true, onSuccess: () => setChosen([]) });
    };

    return (
        <form onSubmit={submit} className="space-y-3">
            <StudentPicker
                value={null}
                onChange={add}
                error={form.errors.student_ids}
                label="Add students"
                hint="Students must be enrolled this year in a class the fee applies to."
            />
            {chosen.length > 0 && (
                <ul className="flex flex-wrap gap-2">
                    {chosen.map((s) => (
                        <li key={s.id} className="rounded-full border px-3 py-1 text-xs">
                            {s.name}{' '}
                            <button
                                type="button"
                                className="ml-1 text-muted-foreground"
                                aria-label={`Remove ${s.name}`}
                                onClick={() => setChosen(chosen.filter((c) => c.id !== s.id))}
                            >
                                ×
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <Button type="submit" size="sm" disabled={form.processing || chosen.length === 0}>
                Assign {chosen.length || ''} student{chosen.length === 1 ? '' : 's'}
            </Button>
        </form>
    );
}

export default function FeeStructure({ structure, assignments, can }) {
    const remove = useAction();
    const base = `/school/finance/fee-structures/${structure.id}`;

    return (
        <>
            <Head title={structure.name} />
            <PageHeader
                title={structure.name}
                description={`${structure.category} · ${structure.frequencyLabel} · ${structure.mandatory ? 'Mandatory' : 'Optional'}`}
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Fee structures', href: '/school/finance/fee-structures' },
                    { title: structure.name },
                ]}
                actions={
                    can.manage && (
                        <>
                            <Button asChild variant="outline">
                                <Link href={`${base}/edit`}>
                                    <Pencil className="size-4" /> Edit
                                </Link>
                            </Button>
                            {structure.status !== 'active' ? (
                                <ActionButton
                                    url={`${base}/activate`}
                                    label="Activate"
                                    variant="default"
                                    size="default"
                                    requireReason={false}
                                    title="Activate this fee?"
                                    description="It will be included the next time invoices are generated for its classes and period. Overlapping mandatory fees of the same category are refused."
                                />
                            ) : (
                                <ActionButton
                                    url={`${base}/deactivate`}
                                    label="Deactivate"
                                    size="default"
                                    requireReason={false}
                                    title="Deactivate this fee?"
                                    description="It will no longer be billed. Invoices already issued are not changed."
                                />
                            )}
                            {structure.status === 'draft' && structure.billedCount === 0 && (
                                <ConfirmDialog
                                    trigger={
                                        <Button variant="outline" aria-label="Delete draft">
                                            <Trash2 className="size-4" />
                                        </Button>
                                    }
                                    title="Delete this draft?"
                                    description="Only a draft that was never billed can be deleted."
                                    confirmLabel="Delete"
                                    destructive
                                    processing={remove.processing}
                                    error={remove.error}
                                    onConfirm={(_, close) => remove.run(base, {}, close, 'delete')}
                                />
                            )}
                        </>
                    )
                }
            />
            <div className="grid gap-4 lg:grid-cols-3">
                <Panel title="Fee" actions={<StatusBadge value={structure.status} />}>
                    <Row label="Amount">
                        <Money value={structure.amount} currency={structure.currency} />
                    </Row>
                    <Row label="Academic year">{structure.year}</Row>
                    <Row label="Term">{structure.term ?? (structure.frequency === 'termly' ? 'Every term' : 'First term billed')}</Row>
                    <Row label="Classes">{structure.allClasses ? 'All classes' : structure.classes.join(', ') || '—'}</Row>
                    <Row label="Due">
                        {structure.dueDate
                            ? formatDate(structure.dueDate)
                            : structure.dueDays !== null
                              ? `${structure.dueDays} days after the invoice date`
                              : 'School default'}
                    </Row>
                    <Row label="Students eligible now">{structure.eligible}</Row>
                    <Row label="Times billed">{structure.billedCount}</Row>
                    <Row label="Created by">{structure.createdBy ?? '—'}</Row>
                    {structure.activatedAt && <Row label="Activated">{formatDate(structure.activatedAt, true)}</Row>}
                    {structure.deactivatedAt && <Row label="Deactivated">{formatDate(structure.deactivatedAt, true)}</Row>}
                    {structure.description && <p className="mt-3 text-xs text-muted-foreground">{structure.description}</p>}
                </Panel>
                {assignments !== null && (
                    <div className="space-y-4 lg:col-span-2">
                        <Panel title={`Students taking this optional fee (${assignments.length})`}>
                            {can.manage && structure.status !== 'inactive' && <AssignStudents structure={structure} />}
                            <div className="mt-4">
                                <SimpleTable
                                    rows={assignments}
                                    empty={{
                                        title: 'No students assigned',
                                        description: 'Optional fees are only billed to the students assigned here.',
                                    }}
                                    columns={[
                                        { key: 'student', label: 'Student', render: (s) => <StudentCell student={s} /> },
                                        { key: 'assignedAt', label: 'Assigned', render: (s) => formatDate(s.assignedAt) },
                                        ...(can.manage
                                            ? [
                                                  {
                                                      key: 'remove',
                                                      label: '',
                                                      align: 'right',
                                                      render: (s) => (
                                                          <Button
                                                              variant="ghost"
                                                              size="sm"
                                                              onClick={() =>
                                                                  router.delete(`${base}/assignments/${s.id}`, { preserveScroll: true })
                                                              }
                                                          >
                                                              Remove
                                                          </Button>
                                                      ),
                                                  },
                                              ]
                                            : []),
                                    ]}
                                />
                            </div>
                        </Panel>
                    </div>
                )}
            </div>
        </>
    );
}
