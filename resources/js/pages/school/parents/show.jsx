import { Head, Link, router } from '@inertiajs/react';
import { Pencil, Trash2 } from 'lucide-react';

import { PortalAccessCard } from '@/components/people/portal-access-card';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useAuthorization } from '@/hooks/use-authorization';

export default function ParentShow({ guardian, students, portalAccess }) {
    const { can } = useAuthorization();
    const base = `/school/parents/${guardian.id}`;

    return (
        <>
            <Head title={guardian.name} />
            <PageHeader
                title={guardian.name}
                breadcrumbs={[{ title: 'Parents/Guardians', href: '/school/parents' }, { title: guardian.name }]}
                actions={
                    <>
                        {can('parents.update') && (
                            <Button variant="outline" asChild>
                                <Link href={`${base}/edit`}>
                                    <Pencil className="size-4" /> Edit
                                </Link>
                            </Button>
                        )}
                        {can('parents.delete') && students.length === 0 && (
                            <ConfirmDialog
                                trigger={
                                    <Button variant="outline" aria-label="Delete parent">
                                        <Trash2 className="size-4" />
                                    </Button>
                                }
                                title="Delete parent record"
                                description="Only parents with no linked students can be deleted."
                                confirmLabel="Delete"
                                destructive
                                onConfirm={(_, close) => router.delete(base, { onSuccess: close })}
                            />
                        )}
                    </>
                }
            />
            <div className="grid gap-4 md:grid-cols-2">
                <section className="panel space-y-2 text-sm">
                    <h2 className="panel-title mb-2">Contact</h2>
                    <p>
                        Phone: {guardian.phone ?? '—'}
                        {guardian.alternativePhone ? ` · ${guardian.alternativePhone}` : ''}
                    </p>
                    <p>Email: {guardian.email ?? '—'}</p>
                    <p>Preferred contact: {guardian.preferredContactMethod ?? '—'}</p>
                    <p>Occupation: {guardian.occupation ?? '—'}</p>
                    <p>Address: {[guardian.addressLine, guardian.city].filter(Boolean).join(', ') || '—'}</p>
                    {guardian.notes && <p className="whitespace-pre-line text-muted-foreground">{guardian.notes}</p>}
                    <p className="pt-2 text-xs text-muted-foreground">
                        {guardian.hasAccount ? 'Has a portal account.' : 'No portal account. Accounts are never created automatically.'}
                    </p>
                </section>
                <section className="panel">
                    <h2 className="panel-title mb-3">Students</h2>
                    {students.length === 0 ? (
                        <p className="text-xs text-muted-foreground">Not linked to any student. Link from a student's record.</p>
                    ) : (
                        <ul className="divide-y">
                            {students.map((s) => (
                                <li key={s.id} className="flex items-center justify-between gap-2 py-2 text-sm">
                                    <div>
                                        <Link href={`/school/students/${s.id}`} className="font-medium hover:text-primary">
                                            {s.name}
                                        </Link>
                                        <p className="text-xs text-muted-foreground">
                                            {s.admissionNumber} · {s.relationship}{' '}
                                            {s.class ? `· ${s.class}${s.stream ? ` ${s.stream}` : ''}` : ''}
                                        </p>
                                    </div>
                                    <div className="flex gap-1">
                                        {s.isPrimary && <Badge>Primary</Badge>}
                                        <StatusBadge value={s.status} />
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
                <PortalAccessCard access={portalAccess} base={base} who="parent" />
            </div>
        </>
    );
}
