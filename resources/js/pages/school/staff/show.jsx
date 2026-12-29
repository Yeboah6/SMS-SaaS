import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { KeyRound, Mail, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { SelectField, TextField, Toggle } from '@/components/forms/fields';
import { DocumentsPanel } from '@/components/people/documents-panel';
import { FormDialog } from '@/components/people/form-dialog';
import { PersonPhoto } from '@/components/people/photo';

import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { TabList } from '@/components/shared/tab-list';
import { Button } from '@/components/ui/button';
import { useAuthorization } from '@/hooks/use-authorization';
import { formatDate } from '@/utils/format';

const tabs = ['Profile', 'Identity and account', 'Classes', 'Documents'];

function Detail({ label, value }) {
    return (
        <div>
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="text-sm whitespace-pre-line">{value || '—'}</dd>
        </div>
    );
}

export default function StaffShow({ category, member, identities, assignments, documents, options }) {
    const { can } = useAuthorization();
    const teaching = category.value === 'teaching';
    const [tab, setTab] = useState('Profile');
    const base = `${category.base}/${member.id}`;
    const canUpdate = can(`${category.permission}.update`);
    const { errors } = usePage().props;

    return (
        <>
            <Head title={member.name} />
            <PageHeader
                title={member.name}
                breadcrumbs={[{ title: category.plural, href: category.base }, { title: member.name }]}
                actions={
                    <>
                        {canUpdate && (
                            <EmploymentDialog
                                base={base}
                                statuses={options.statuses}
                                current={member.employmentStatus}
                                hasAccount={member.hasAccount}
                                canSuspend={can('users.manage')}
                            />
                        )}
                        {canUpdate && (
                            <Button variant="outline" asChild>
                                <Link href={`${base}/edit`}>
                                    <Pencil className="size-4" /> Edit
                                </Link>
                            </Button>
                        )}
                        {can(`${category.permission}.delete`) && (
                            <ConfirmDialog
                                trigger={
                                    <Button variant="outline" aria-label="Delete record">
                                        <Trash2 className="size-4" />
                                    </Button>
                                }
                                title="Delete record"
                                description="Usually you should record that the person left (employment status) instead. Deletion is refused while they hold classes or subjects; their internal identity stays reserved."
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
                <PersonPhoto base={base} name={member.name} hasPhoto={member.hasPhoto} canChange={canUpdate} />
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-mono text-sm">{member.staffNumber}</span>
                        <StatusBadge value={member.employmentStatus} />
                    </div>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {[member.jobTitle, member.department, member.employmentType].filter(Boolean).join(' · ') || '—'}
                    </p>
                    {member.identity && <p className="mt-1 font-mono text-xs">{member.identity}</p>}
                </div>
            </div>

            <TabList tabs={tabs.filter((t) => t !== 'Classes' || teaching)} value={tab} onChange={setTab} />

            {tab === 'Profile' && (
                <div className="grid gap-4 md:grid-cols-2">
                    <section className="panel">
                        <h2 className="panel-title mb-3">Personal details</h2>
                        <dl className="grid gap-3 sm:grid-cols-2">
                            <Detail label="Phone" value={member.phone} />
                            <Detail label="Personal email" value={member.email} />
                            <Detail label="Date of birth" value={member.dateOfBirth ? formatDate(member.dateOfBirth) : null} />
                            <Detail label="Address" value={[member.addressLine, member.city, member.region].filter(Boolean).join(', ')} />
                            <Detail
                                label="Emergency contact"
                                value={[member.emergencyContactName, member.emergencyContactRelationship, member.emergencyContactPhone]
                                    .filter(Boolean)
                                    .join(' · ')}
                            />
                        </dl>
                    </section>
                    <section className="panel">
                        <h2 className="panel-title mb-3">Employment</h2>
                        <dl className="grid gap-3 sm:grid-cols-2">
                            <Detail label="Employment date" value={member.employmentDate ? formatDate(member.employmentDate) : null} />
                            <Detail label={teaching ? 'Specialisations' : 'Skills'} value={member.specializations.join(', ')} />
                            <Detail label="Qualifications" value={member.qualifications} />
                            <Detail label="Certifications" value={member.certifications} />
                            <Detail label="Previous experience" value={member.previousExperience} />
                            <Detail label="Notes" value={member.notes} />
                        </dl>
                    </section>
                </div>
            )}

            {tab === 'Identity and account' && (
                <div className="grid gap-4 md:grid-cols-2">
                    <section className="panel space-y-3">
                        <div className="flex items-center justify-between gap-2">
                            <h2 className="panel-title">Internal identity</h2>
                            {can('teachers.manage_identity') &&
                                (member.identity ? (
                                    <ConfirmDialog
                                        trigger={
                                            <Button size="sm" variant="outline">
                                                <KeyRound className="size-4" /> Regenerate
                                            </Button>
                                        }
                                        title="Regenerate internal identity"
                                        description="The current identity is retired and stays reserved for this person; a new one is created from their current name. The change is recorded and the person is told if they have an account."
                                        confirmLabel="Regenerate"
                                        requireReason
                                        onConfirm={(reason, close) =>
                                            router.post(`${base}/identity`, { reason }, { preserveScroll: true, onSuccess: close })
                                        }
                                    />
                                ) : (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() => router.post(`${base}/identity/assign`, {}, { preserveScroll: true })}
                                    >
                                        <KeyRound className="size-4" /> Assign identity
                                    </Button>
                                ))}
                        </div>
                        <p className="text-xs text-muted-foreground">
                            An identifier inside the school system. It is not an email inbox and cannot receive email.
                        </p>
                        {errors.identity && <p className="text-xs text-destructive">{errors.identity}</p>}
                        {identities.length === 0 ? (
                            <p className="text-xs text-muted-foreground">No internal identity.</p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {identities.map((i) => (
                                    <li key={i.identity} className="flex items-center justify-between gap-2 py-2">
                                        <div>
                                            <p className="font-mono text-xs">{i.identity}</p>
                                            <p className="text-xs text-muted-foreground">
                                                {i.assignedAt ? `Assigned ${formatDate(i.assignedAt)}` : ''}
                                                {i.retiredAt ? ` · retired ${formatDate(i.retiredAt)}` : ''}
                                                {i.reason ? ` · ${i.reason}` : ''}
                                            </p>
                                        </div>
                                        <StatusBadge value={i.status} />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                    <section className="panel space-y-3">
                        <h2 className="panel-title">Login account</h2>
                        {member.account ? (
                            <p className="text-sm">
                                Linked to {member.account.name} ({member.account.email}). Manage access under Users and access.
                            </p>
                        ) : (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    {member.invitationPending
                                        ? 'An invitation is waiting to be accepted.'
                                        : 'No account. Invite the person to create one; it is linked to this record when they accept.'}
                                </p>
                                {can('users.manage') && options.roles.length > 0 && (
                                    <InviteDialog base={base} email={member.email ?? ''} roles={options.roles} />
                                )}
                            </>
                        )}
                    </section>
                </div>
            )}

            {tab === 'Classes' && teaching && (
                <section className="panel space-y-3">
                    <div className="flex items-center justify-between gap-2">
                        <div>
                            <h2 className="panel-title">Classes and subjects</h2>
                            <p className="text-xs text-muted-foreground">
                                Current teaching responsibilities. Lessons are scheduled on the Timetable page.
                            </p>
                        </div>
                        {can('teachers.update') && <AssignDialog base={base} classes={options.classes} subjects={options.subjects} />}
                    </div>
                    {assignments.length === 0 ? (
                        <p className="text-xs text-muted-foreground">No classes assigned.</p>
                    ) : (
                        <ul className="divide-y text-sm">
                            {assignments.map((a) => (
                                <li key={a.id} className="flex items-center justify-between gap-2 py-2">
                                    <span>
                                        {a.class} {a.subject ? `· ${a.subject}` : '(class teacher duties)'}
                                    </span>
                                    {can('teachers.update') && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            aria-label="Remove assignment"
                                            onClick={() => router.delete(`${base}/assignments/${a.id}`, { preserveScroll: true })}
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            )}

            {tab === 'Documents' && (
                <DocumentsPanel base={base} documents={documents} types={options.documentTypes} canManage={can('staff.manage_documents')} />
            )}
        </>
    );
}

function EmploymentDialog({ base, statuses, current, hasAccount, canSuspend }) {
    const form = useForm({ employment_status: statuses.find((s) => s.value !== current)?.value ?? '', reason: '', suspend_account: false });

    return (
        <FormDialog
            trigger={<Button variant="outline">Employment status</Button>}
            title="Change employment status"
            description="The person's login account is not changed unless you choose to suspend it."
            submitLabel="Save"
            processing={form.processing}
            onSubmit={(close) => form.post(`${base}/employment`, { preserveScroll: true, onSuccess: close })}
        >
            <SelectField
                id="employment_status"
                label="Status"
                options={statuses.filter((s) => s.value !== current)}
                value={form.data.employment_status}
                onChange={(v) => form.setData('employment_status', v)}
                error={form.errors.employment_status}
            />
            <TextField
                id="employment-reason"
                label="Reason"
                required
                maxLength={255}
                value={form.data.reason}
                onChange={(v) => form.setData('reason', v)}
                error={form.errors.reason}
            />
            {hasAccount && canSuspend && (
                <Toggle
                    id="suspend_account"
                    label="Also suspend their school account"
                    description="They will no longer be able to sign in to this school."
                    checked={form.data.suspend_account}
                    onChange={(v) => form.setData('suspend_account', v)}
                />
            )}
        </FormDialog>
    );
}

function InviteDialog({ base, email, roles }) {
    const form = useForm({ email, role_id: roles[0]?.value ?? '' });

    return (
        <FormDialog
            trigger={
                <Button size="sm">
                    <Mail className="size-4" /> Invite to create an account
                </Button>
            }
            title="Invite to the school"
            description="The invitation goes to the person's real email address through the configured mail service. Their internal identity is mentioned for information only."
            submitLabel="Send invitation"
            processing={form.processing}
            onSubmit={(close) => form.post(`${base}/invite`, { preserveScroll: true, onSuccess: close })}
        >
            <TextField
                id="invite-email"
                label="Email address"
                type="email"
                required
                value={form.data.email}
                onChange={(v) => form.setData('email', v)}
                error={form.errors.email}
            />
            <SelectField
                id="invite-role"
                label="Role"
                options={roles}
                value={form.data.role_id}
                onChange={(v) => form.setData('role_id', v)}
                error={form.errors.role_id}
            />
        </FormDialog>
    );
}

function AssignDialog({ base, classes, subjects }) {
    const form = useForm({ school_class_id: classes[0]?.value ?? '', subject_id: '' });

    return (
        <FormDialog
            trigger={
                <Button size="sm">
                    <Plus className="size-4" /> Assign
                </Button>
            }
            title="Assign class or subject"
            submitLabel="Assign"
            processing={form.processing}
            onSubmit={(close) =>
                form.post(`${base}/assignments`, {
                    preserveScroll: true,
                    onSuccess: () => {
                        form.reset();
                        close();
                    },
                })
            }
        >
            <SelectField
                id="assign-class"
                label="Class"
                options={classes}
                value={form.data.school_class_id}
                onChange={(v) => form.setData('school_class_id', v)}
                error={form.errors.school_class_id}
            />
            <SelectField
                id="assign-subject"
                label="Subject"
                optional
                placeholder="Whole class (no specific subject)"
                options={subjects}
                value={form.data.subject_id}
                onChange={(v) => form.setData('subject_id', v)}
                error={form.errors.subject_id}
            />
        </FormDialog>
    );
}
