import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { Can } from '@/components/shared/can';
import { EmptyState } from '@/components/shared/empty-state';
import { PageHeader } from '@/components/shared/page-header';
import { StatusBadge } from '@/components/shared/status-badge';
import { Button } from '@/components/ui/button';

export default function Classes({ classes }) {
    return (
        <>
            <Head title="Classes" />
            <PageHeader
                title="Classes"
                description="The school's classes and streams, with their current number of active students."
                breadcrumbs={[{ title: 'Academics' }, { title: 'Classes' }]}
                actions={
                    <Can permission="classes.create">
                        <Button asChild>
                            <Link href="/school/classes/create">
                                <Plus className="size-4" /> Add class
                            </Link>
                        </Button>
                    </Can>
                }
            />
            <section className="panel !p-0">
                {classes.length === 0 ? (
                    <EmptyState title="No classes yet" description="Create the school's classes before admitting students." />
                ) : (
                    <div className="table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    {['Class', 'Code', 'Streams', 'Class teacher', 'Students', 'Subjects', 'Status'].map((h) => (
                                        <th key={h}>{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {classes.map((c) => (
                                    <tr key={c.id}>
                                        <td>
                                            <Link href={`/school/classes/${c.id}`} className="font-medium hover:text-primary">
                                                {c.name}
                                            </Link>
                                        </td>
                                        <td className="font-mono text-xs">{c.code}</td>
                                        <td>{c.streamNames.join(', ') || '—'}</td>
                                        <td>{c.classTeacher ?? '—'}</td>
                                        <td>
                                            {c.students}
                                            {c.capacity ? ` / ${c.capacity}` : ''}
                                        </td>
                                        <td>{c.subjectCount ?? 0}</td>
                                        <td>
                                            <StatusBadge value={c.status} />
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
