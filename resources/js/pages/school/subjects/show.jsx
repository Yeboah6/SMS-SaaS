import { Head, Link, router } from '@inertiajs/react';
import { Pencil, Trash2 } from 'lucide-react';

import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';
import { useAuthorization } from '@/hooks/use-authorization';

export default function SubjectShow({ subject }) {
    const { can } = useAuthorization();
    const base = `/school/subjects/${subject.id}`;

    return (
        <>
            <Head title={subject.name} />
            <PageHeader
                title={subject.name}
                description={`${subject.code} · ${subject.categoryLabel}${subject.subjectGroup ? ` · ${subject.subjectGroup}` : ''}`}
                breadcrumbs={[{ title: 'Subjects', href: '/school/subjects' }, { title: subject.name }]}
                actions={
                    <>
                        {can('subjects.update') && (
                            <Button variant="outline" asChild>
                                <Link href={`${base}/edit`}>
                                    <Pencil className="size-4" /> Edit
                                </Link>
                            </Button>
                        )}
                        {can('subjects.delete') && (
                            <ConfirmDialog
                                trigger={
                                    <Button variant="outline" aria-label="Delete subject">
                                        <Trash2 className="size-4" />
                                    </Button>
                                }
                                title="Delete subject"
                                description="A subject linked to classes or teachers cannot be deleted: make it inactive instead."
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
                    <div className="flex items-center gap-2">
                        <StatusBadge value={subject.status} />
                    </div>
                    <p>{subject.description ?? 'No description.'}</p>
                    <p className="text-xs text-muted-foreground">
                        Education levels:{' '}
                        {subject.educationLevels.length ? subject.educationLevels.map((l) => l.replace('_', ' ')).join(', ') : 'any'}
                    </p>
                </section>
                <section className="panel">
                    <h2 className="panel-title mb-3">Taught in</h2>
                    {subject.classes.length === 0 ? (
                        <p className="text-xs text-muted-foreground">Not linked to any class. Link it from a class page.</p>
                    ) : (
                        <ul className="flex flex-wrap gap-2">
                            {subject.classes.map((c) => (
                                <li key={c.id}>
                                    <Link
                                        href={`/school/classes/${c.id}`}
                                        className="rounded-full border px-3 py-1 text-xs hover:text-primary"
                                    >
                                        {c.name}
                                        {c.compulsory ? '' : ' (elective)'}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </>
    );
}
