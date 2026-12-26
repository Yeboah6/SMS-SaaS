import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowRightLeft, Pencil, Trash2, UserCheck } from 'lucide-react';
import { useState } from 'react';
import { SelectField, TextField } from '@/components/forms/fields';
import { DocumentsPanel } from '@/components/people/documents-panel';
import { FormDialog } from '@/components/people/form-dialog';
import { GuardiansPanel } from '@/components/people/guardians-panel';
import { NotesPanel } from '@/components/people/notes-panel';
import { PersonPhoto } from '@/components/people/photo';
import { currentYear, PlacementFields } from '@/components/people/placement-fields';
import { PortalAccessCard } from '@/components/people/portal-access-card';

import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { InputError } from '@/components/shared/input-error';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { TabList } from '@/components/shared/tab-list';
import { Button } from '@/components/ui/button';
import { useAuthorization } from '@/hooks/use-authorization';
import { formatDate } from '@/utils/format';

const tabs = ['Profile', 'Enrolment', 'Parents', 'Notes', 'Documents'];
const today = () => new Date().toISOString().slice(0, 10);

function Detail({ label, value }) {
    return (
        <div>
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="text-sm">{value || '—'}</dd>
        </div>
    );
}

export default function StudentShow({ student, enrolments, currentEnrolment, guardians, notes, documents, options, portalAccess }) {
    const { can } = useAuthorization();
    const [tab, setTab] = useState('Profile');
    const base = `/school/students/${student.id}`;
    const isApplicant = student.status === 'applicant';
    const hasLeft = options.leavingStatuses.includes(student.status);

    return (
        <>
            <Head title={student.name} />
            <PageHeader
                title={student.name}
                breadcrumbs={[{ title: 'Students', href: '/school/students' }, { title: student.name }]}
                actions={
                    <>
                        {((isApplicant && can('students.admit')) || (hasLeft && can('students.manage_enrolments'))) && (
                            <EnrolDialog base={base} options={options} returning={hasLeft} />
                        )}
                        {currentEnrolment && can('students.manage_enrolments') && (
                            <ChangeClassDialog base={base} options={options} current={currentEnrolment} />
                        )}
                        {can('students.change_status') && student.allowedStatuses.length > 0 && (
                            <StatusDialog base={base} statuses={student.allowedStatuses} leaving={options.leavingStatuses} />
                        )}
                        {can('students.update') && (
                            <Button variant="outline" asChild>
                                <Link href={`${base}/edit`}>
                                    <Pencil className="size-4" /> Edit
                                </Link>
                            </Button>
                        )}
                        {isApplicant && can('students.delete') && (
                            <ConfirmDialog
                                trigger={
                                    <Button variant="outline" aria-label="Delete applicant">
                                        <Trash2 className="size-4" />
                                    </Button>
                                }
                                title="Delete applicant"
                                description="Only applicants who were never enrolled can be deleted. The deletion is recorded."
                                confirmLabel="Delete"
                                destructive
                                requireReason
                                onConfirm={(reason, close) => router.delete(base, { data: { reason }, onSuccess: close })}
                            />
                        )}
                    </>
                }
            />

            <div className="panel mb-4 flex flex-wrap items-center gap-4">
                <PersonPhoto base={base} name={student.name} hasPhoto={student.hasPhoto} canChange={can('students.update')} />
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-mono text-sm">{student.admissionNumber}</span>
                        <StatusBadge value={student.status} />
                    </div>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {student.class ? `${student.class}${student.stream ? ` ${student.stream}` : ''}` : 'Not enrolled'} ·{' '}
                        {student.gender}
                        {student.dateOfBirth ? ` · born ${formatDate(student.dateOfBirth)}` : ''}
                    </p>
                </div>
            </div>

            <TabList tabs={tabs.filter((t) => t !== 'Parents' || guardians !== null)} value={tab} onChange={setTab} />

            {tab === 'Profile' && (
                <div className="grid gap-4 md:grid-cols-2">
                    <section className="panel">
                        <h2 className="panel-title mb-3">Personal details</h2>
                        <dl className="grid gap-3 sm:grid-cols-2">
                            <Detail label="Preferred name" value={student.preferredName} />
                            <Detail label="Nationality" value={student.nationality} />
                            <Detail label="Place of birth" value={student.placeOfBirth} />
                            <Detail label="Category" value={student.category} />
                            <Detail label="Phone" value={student.phone} />
                            <Detail label="Email" value={student.email} />
                            <Detail
                                label="Address"
                                value={[student.addressLine, student.city, student.region].filter(Boolean).join(', ')}
                            />
                            <Detail label="Postal address" value={student.postalAddress} />
                        </dl>
                    </section>
                    <section className="panel">
                        <h2 className="panel-title mb-3">Admission</h2>
                        <dl className="grid gap-3 sm:grid-cols-2">
                            <Detail label="Admission date" value={student.admissionDate ? formatDate(student.admissionDate) : null} />
                            <Detail label="Admission year" value={student.admissionYear} />
                            <Detail label="Admission type" value={student.admissionSource?.replace('_', ' ')} />
                            <Detail label="Previous school" value={student.previousSchool} />
                            <Detail label="Record created" value={student.createdAt ? formatDate(student.createdAt) : null} />
                            <Detail
                                label="Status changed"
                                value={student.statusChangedAt ? formatDate(student.statusChangedAt, true) : null}
                            />
                        </dl>
                    </section>
                    {student.sensitiveVisible && (
                        <section className="panel md:col-span-2">
                            <h2 className="panel-title mb-3">Health and support (confidential)</h2>
                            <dl className="grid gap-3 sm:grid-cols-2">
                                <Detail label="Medical information" value={student.medicalInformation} />
                                <Detail label="Special support needs" value={student.supportNeeds} />
                            </dl>
                        </section>
                    )}
                    <PortalAccessCard access={portalAccess} base={base} who="student" />
                </div>
            )}

            {tab === 'Enrolment' && (
                <section className="panel space-y-4">
                    <h2 className="panel-title">Enrolment history</h2>
                    {enrolments.length === 0 ? (
                        <p className="text-xs text-muted-foreground">
                            Not enrolled yet. {isApplicant && 'Use Admit to place the student in a class.'}
                        </p>
                    ) : (
                        <ul className="space-y-3">
                            {enrolments.map((e) => (
                                <li key={e.id} className="rounded-xl border p-3 text-sm">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <p className="font-medium">
                                            {e.year} · {e.class}
                                            {e.stream ? ` ${e.stream}` : ''}
                                        </p>
                                        <StatusBadge value={e.status} />
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        Enrolled {e.enrolledOn ? formatDate(e.enrolledOn) : '—'}
                                        {e.endedOn && ` · ended ${formatDate(e.endedOn)}`}
                                        {e.endReason && ` · ${e.endReason}`}
                                    </p>
                                    {e.assignments.length > 1 && (
                                        <ol className="mt-2 space-y-1 border-l pl-3 text-xs text-muted-foreground">
                                            {e.assignments.map((a, i) => (
                                                <li key={i}>
                                                    {a.class}
                                                    {a.stream ? ` ${a.stream}` : ''}: {a.from ? formatDate(a.from) : ''} –{' '}
                                                    {a.to ? formatDate(a.to) : 'now'}
                                                    {a.reason && ` (${a.reason})`}
                                                </li>
                                            ))}
                                        </ol>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            )}

            {tab === 'Parents' && guardians !== null && (
                <GuardiansPanel
                    studentId={student.id}
                    guardians={guardians}
                    relationships={options.relationships}
                    canManage={can('parents.manage_relationships')}
                    canCreate={can('parents.create')}
                />
            )}

            {tab === 'Notes' && (
                <NotesPanel
                    studentId={student.id}
                    notes={notes}
                    categories={options.noteCategories}
                    visibilities={options.noteVisibilities}
                    canCreate={can('students.manage_notes')}
                />
            )}

            {tab === 'Documents' && (
                <DocumentsPanel
                    base={base}
                    documents={documents}
                    types={options.documentTypes}
                    canManage={can('students.manage_documents')}
                />
            )}
        </>
    );
}

function EnrolDialog({ base, options, returning }) {
    const form = useForm({
        academic_year_id: currentYear(options),
        school_class_id: '',
        class_stream_id: '',
        enrolled_on: today(),
        reason: '',
    });
    const errors = form.errors;
    const set = (key) => (value) => form.setData((previous) => ({ ...previous, [key]: value }));

    return (
        <FormDialog
            trigger={
                <Button>
                    <UserCheck className="size-4" /> {returning ? 'Re-enrol' : 'Admit'}
                </Button>
            }
            title={returning ? 'Re-enrol student' : 'Admit student'}
            description="The student becomes active and counts against the school's permitted capacity. The server checks the capacity before enrolling."
            submitLabel={returning ? 'Re-enrol' : 'Admit'}
            processing={form.processing}
            onSubmit={(close) => form.post(`${base}/enrol`, { preserveScroll: true, onSuccess: close })}
        >
            <PlacementFields
                options={options}
                yearId={form.data.academic_year_id}
                classId={form.data.school_class_id}
                streamId={form.data.class_stream_id}
                errors={errors}
                onYear={set('academic_year_id')}
                onClass={set('school_class_id')}
                onStream={set('class_stream_id')}
            />
            <TextField
                id="enrolled_on"
                label="Enrolment date"
                type="date"
                max={today()}
                value={form.data.enrolled_on}
                onChange={set('enrolled_on')}
                error={errors.enrolled_on}
            />
            {returning && (
                <TextField
                    id="enrol-reason"
                    label="Reason"
                    optional
                    maxLength={255}
                    value={form.data.reason}
                    onChange={set('reason')}
                    error={errors.reason}
                />
            )}
            <InputError message={errors.capacity ?? errors.student} />
        </FormDialog>
    );
}

function ChangeClassDialog({ base, options, current }) {
    const form = useForm({ school_class_id: current.classId, class_stream_id: current.streamId, effective_from: today(), reason: '' });
    const errors = form.errors;
    const set = (key) => (value) => form.setData((previous) => ({ ...previous, [key]: value }));

    return (
        <FormDialog
            trigger={
                <Button variant="outline">
                    <ArrowRightLeft className="size-4" /> Change class
                </Button>
            }
            title="Change class or stream"
            description="The enrolment and the student's place are unchanged. The previous class is kept in the history."
            submitLabel="Change class"
            processing={form.processing}
            onSubmit={(close) => form.post(`${base}/class`, { preserveScroll: true, onSuccess: close })}
        >
            <PlacementFields
                options={options}
                classId={form.data.school_class_id}
                streamId={form.data.class_stream_id}
                errors={errors}
                onClass={set('school_class_id')}
                onStream={set('class_stream_id')}
            />
            <TextField
                id="effective_from"
                label="Effective from"
                type="date"
                max={today()}
                value={form.data.effective_from}
                onChange={set('effective_from')}
                error={errors.effective_from}
            />
            <TextField
                id="class-reason"
                label="Reason"
                required
                maxLength={255}
                value={form.data.reason}
                onChange={set('reason')}
                error={errors.reason}
            />
        </FormDialog>
    );
}

function StatusDialog({ base, statuses, leaving }) {
    const form = useForm({ status: statuses[0]?.value ?? '', reason: '', effective_on: today() });

    return (
        <FormDialog
            trigger={<Button variant="outline">Change status</Button>}
            title="Change status"
            description={
                leaving.includes(form.data.status)
                    ? 'The current enrolment ends and the place is freed. The history is kept.'
                    : 'A suspended student keeps their enrolment and place.'
            }
            submitLabel="Change status"
            processing={form.processing}
            onSubmit={(close) => form.post(`${base}/status`, { preserveScroll: true, onSuccess: close })}
        >
            <SelectField
                id="status"
                label="New status"
                options={statuses}
                value={form.data.status}
                onChange={(v) => form.setData('status', v)}
                error={form.errors.status}
            />
            <TextField
                id="effective_on"
                label="Effective date"
                type="date"
                max={today()}
                value={form.data.effective_on}
                onChange={(v) => form.setData('effective_on', v)}
                error={form.errors.effective_on}
            />
            <TextField
                id="status-reason"
                label="Reason"
                required
                maxLength={255}
                value={form.data.reason}
                onChange={(v) => form.setData('reason', v)}
                error={form.errors.reason}
            />
        </FormDialog>
    );
}
