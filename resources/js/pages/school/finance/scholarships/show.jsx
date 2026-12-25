import { Head, Link, useForm } from '@inertiajs/react';
import { Pencil, Plus } from 'lucide-react';
import { useState } from 'react';

import { SelectField, TextareaField } from '@/components/forms/fields';
import { ActionButton, DecisionButtons, IndependenceNote, reductionLabel, SimpleTable, StudentCell } from '@/components/finance/shared';
import { StudentPicker } from '@/components/finance/student-picker';
import { FormDialog } from '@/components/people/form-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Panel, Row } from '@/components/subscriptions/panels';
import { Button } from '@/components/ui/button';

function AwardDialog({ scholarship, years }) {
    const [student, setStudent] = useState(null);
    const form = useForm({ student_id: '', academic_year_id: years[0]?.value ?? '', academic_term_id: '', reason: '' });
    const year = years.find((y) => y.value === form.data.academic_year_id);

    return (
        <FormDialog
            trigger={
                <Button>
                    <Plus className="size-4" /> Award to a student
                </Button>
            }
            title={`Award ${scholarship.name}`}
            description="The award applies once approved by someone other than you, to invoices generated after that."
            submitLabel="Record award"
            processing={form.processing}
            onSubmit={(close) =>
                form.post(`/school/finance/scholarships/${scholarship.id}/awards`, {
                    preserveScroll: true,
                    onSuccess: () => {
                        form.reset();
                        setStudent(null);
                        close();
                    },
                })
            }
        >
            <StudentPicker
                value={student}
                onChange={(s) => {
                    setStudent(s);
                    form.setData('student_id', s?.id ?? '');
                }}
                error={form.errors.student_id}
            />
            <SelectField
                id="award-year"
                label="Academic year"
                options={years}
                value={form.data.academic_year_id}
                onChange={(v) => form.setData((d) => ({ ...d, academic_year_id: v, academic_term_id: '' }))}
                error={form.errors.academic_year_id}
            />
            <SelectField
                id="award-term"
                label="Term"
                placeholder="Whole year"
                options={year?.terms ?? []}
                value={form.data.academic_term_id}
                onChange={(v) => form.setData('academic_term_id', v)}
                error={form.errors.academic_term_id}
            />
            <TextareaField
                id="award-reason"
                label="Reason"
                maxLength={500}
                rows={3}
                value={form.data.reason}
                onChange={(v) => form.setData('reason', v)}
                error={form.errors.reason}
            />
        </FormDialog>
    );
}

export default function Scholarship({ scholarship, awards, years, can, currency }) {
    return (
        <>
            <Head title={scholarship.name} />
            <PageHeader
                title={scholarship.name}
                description={`${reductionLabel(scholarship.type, scholarship.value, currency)} of ${scholarship.category ?? 'all fees'}`}
                breadcrumbs={[
                    { title: 'School finance', href: '/school/finance' },
                    { title: 'Scholarships', href: '/school/finance/scholarships' },
                    { title: scholarship.name },
                ]}
                actions={
                    can.manage && (
                        <>
                            <Button asChild variant="outline">
                                <Link href={`/school/finance/scholarships/${scholarship.id}/edit`}>
                                    <Pencil className="size-4" /> Edit
                                </Link>
                            </Button>
                            {scholarship.status === 'active' && <AwardDialog scholarship={scholarship} years={years} />}
                        </>
                    )
                }
            />
            <div className="grid gap-4 lg:grid-cols-3">
                <Panel title="Scholarship" actions={<StatusBadge value={scholarship.status} />}>
                    <Row label="Covers">{reductionLabel(scholarship.type, scholarship.value, currency)}</Row>
                    <Row label="Fees">{scholarship.category ?? 'All fees'}</Row>
                    <Row label="Sponsor">{scholarship.sponsor ?? '—'}</Row>
                    {scholarship.description && <p className="mt-3 text-xs text-muted-foreground">{scholarship.description}</p>}
                </Panel>
                <div className="lg:col-span-2">
                    <Panel title="Awards">
                        <SimpleTable
                            rows={awards}
                            empty={{ title: 'No awards yet', description: 'Students awarded this scholarship appear here.' }}
                            columns={[
                                { key: 'student', label: 'Student', render: (a) => <StudentCell student={a.student} /> },
                                { key: 'period', label: 'Period', render: (a) => `${a.term ?? 'Whole year'} · ${a.year ?? ''}` },
                                {
                                    key: 'reason',
                                    label: 'Reason',
                                    render: (a) => (
                                        <div className="max-w-xs text-xs">
                                            <p>{a.reason}</p>
                                            <p className="text-muted-foreground">
                                                Asked by {a.requestedBy ?? '—'}
                                                {a.decidedBy ? ` · decided by ${a.decidedBy}` : ''}
                                            </p>
                                            {a.decisionNote && <p className="text-muted-foreground">Note: {a.decisionNote}</p>}
                                            {a.independence && (
                                                <IndependenceNote conflict={a.independence} noun="award" className="text-warning" />
                                            )}
                                        </div>
                                    ),
                                },
                                { key: 'applied', label: 'Lines', align: 'right' },
                                { key: 'status', label: 'Status', render: (a) => <StatusBadge value={a.status} /> },
                                {
                                    key: 'actions',
                                    label: '',
                                    render: (a) => (
                                        <div className="flex justify-end gap-2">
                                            {a.canDecide && (
                                                <DecisionButtons base={`/school/finance/scholarships/awards/${a.id}`} noun="award" />
                                            )}
                                            {a.canRevoke && (
                                                <ActionButton
                                                    url={`/school/finance/scholarships/awards/${a.id}/revoke`}
                                                    label="Revoke"
                                                    destructive
                                                    field="note"
                                                    title="Revoke this award?"
                                                    description="It stops applying to invoices generated from now on. Invoices already issued keep it."
                                                />
                                            )}
                                        </div>
                                    ),
                                },
                            ]}
                        />
                    </Panel>
                </div>
            </div>
        </>
    );
}
